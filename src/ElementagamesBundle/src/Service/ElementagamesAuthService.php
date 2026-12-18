<?php

namespace App\ElementagamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesCaptchaRequiredException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaLoginResult;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Service\AuthSessionStore;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Elementa Games account login: email + password, then a Tencent captcha when the login server asks for one.
 *
 * The device id (udid) is chosen before the first call and kept in the login session, so the captcha retry and the
 * stored account use the same one. Re-logins reuse the account's udid: Elementa then knows the device and normally
 * skips the captcha, and the new login replaces the account's session (the previous channelToken stops working).
 */
class ElementagamesAuthService
{
    /** Tickets the Tencent widget makes up when it could not run: not a solved captcha. */
    private const array FALLBACK_TICKET_PREFIXES = ['trerror_', 'errcap_'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ElementagamesAccountRepository $accountRepository,
        private readonly ElementaSdkClient $sdkClient,
        private readonly ElementagamesProfileSyncService $profileSyncService,
        private readonly AuthSessionStore $authSessionStore,
        #[Target('elementagames.auth_session.cache')]
        private readonly CacheItemPoolInterface $authSessionCache,
        private readonly ClockInterface $clock,
        #[Target('elementagames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function startLogin(User $user, string $email, #[\SensitiveParameter] string $password, ?ElementagamesAccount $reloginAccount = null): LoginStepResult
    {
        if ($reloginAccount !== null && $reloginAccount->getUser()?->getId() !== $user->getId()) {
            throw new AccessDeniedException('Cannot re-login an account belonging to another user.');
        }

        $email = self::normalizeEmail($email);

        // Logging in another stored account from a new device would end its session, and the login would then be
        // refused as not matching the account being re-logged: stop before any call
        if ($reloginAccount !== null) {
            $owner = $this->accountRepository->findOneBy(['user' => $user, 'email' => $email]);
            if ($owner !== null && $owner->getId() !== $reloginAccount->getId()) {
                throw new ElementagamesApiException(sprintf(
                    'This email address belongs to Elementa Games Account #%d: use Re-login on that account instead.',
                    $owner->getId(),
                ));
            }
        }

        $udid = $this->pickUdid($user, $email, $reloginAccount);

        return $this->attemptLogin($user, $email, $password, $udid, $reloginAccount?->getId(), null, null);
    }

    /**
     * Sends the login again with the solved captcha.
     *
     * @param array<string, mixed> $captchaPayload {ticket, randstr} from the Tencent widget
     */
    public function submitCaptcha(User $user, string $loginSessionId, array $captchaPayload): LoginStepResult
    {
        $session = $this->getLoginSession($user, $loginSessionId);

        $ticket = is_string($captchaPayload['ticket'] ?? null) ? trim($captchaPayload['ticket']) : '';
        $randstr = $captchaPayload['randstr'] ?? $captchaPayload['randStr'] ?? '';
        $randstr = is_string($randstr) ? trim($randstr) : '';
        if ($ticket === '') {
            throw new BadRequestHttpException('The captcha result is missing, please solve the captcha again.');
        }
        foreach (self::FALLBACK_TICKET_PREFIXES as $prefix) {
            if (str_starts_with($ticket, $prefix)) {
                throw new BadRequestHttpException('The captcha could not load correctly, please reload it and try again.');
            }
        }

        return $this->attemptLogin(
            $user,
            (string) $session['email'],
            $this->authSessionStore->decryptSecret((string) $session['password']),
            (string) $session['udid'],
            isset($session['reloginAccountId']) ? (int) $session['reloginAccountId'] : null,
            ['ticket' => $ticket, 'randstr' => $randstr],
            $loginSessionId,
        );
    }

    /**
     * Captcha configuration of a pending login, for the captcha frame.
     *
     * @return array<string, mixed>
     */
    public function getSessionCaptchaConfig(User $user, string $loginSessionId): array
    {
        $session = $this->getLoginSession($user, $loginSessionId);
        if (!is_array($session['captcha'] ?? null)) {
            throw new BadRequestHttpException('No captcha is pending for this login.');
        }

        return $session['captcha'];
    }

    /**
     * @param array{ticket: string, randstr: string}|null $captcha
     */
    private function attemptLogin(
        User $user,
        string $email,
        #[\SensitiveParameter] string $password,
        string $udid,
        ?int $reloginAccountId,
        ?array $captcha,
        ?string $loginSessionId,
    ): LoginStepResult {
        try {
            try {
                $login = $this->sdkClient->webLogin($email, $password, $udid, $captcha);
            } catch (ElementagamesCaptchaRequiredException $e) {
                return $this->captchaStep($user, $e, $email, $password, $udid, $reloginAccountId, $loginSessionId);
            }

            $reloginAccount = null;
            if ($reloginAccountId !== null) {
                $reloginAccount = $this->accountRepository->find($reloginAccountId)
                    ?? throw new BadRequestHttpException('The account to re-login no longer exists.');
            }

            $account = $this->finalizeAccount($user, $login, $email, $udid, $reloginAccount);
        } catch (ElementagamesUnavailableException $e) {
            // An outage ends nothing: the pending login stays, so the captcha can be sent again
            throw $e;
        } catch (\Throwable $e) {
            // Any other end of the login: the pending login (and its encrypted password) goes at once
            $this->deleteLoginSession($loginSessionId);

            throw $e;
        }

        $this->deleteLoginSession($loginSessionId);

        return new LoginStepResult(status: LoginStepResult::STATUS_AUTHENTICATED, account: $account);
    }

    private function captchaStep(
        User $user,
        ElementagamesCaptchaRequiredException $e,
        string $email,
        #[\SensitiveParameter] string $password,
        string $udid,
        ?int $reloginAccountId,
        ?string $loginSessionId,
    ): LoginStepResult {
        if ($e->getVerifierType() !== null && $e->getVerifierType() !== ElementaSdkClient::VERIFIER_TENCENT) {
            throw new ElementagamesApiException(sprintf('Elementa Games asked for a verification this site does not support (%s).', $e->getVerifierType()));
        }

        $captchaConfig = ['provider' => 'tencent', 'app_id' => ElementaSdkClient::TENCENT_CAPTCHA_APP_ID];
        $data = [
            'email' => $email,
            'password' => $this->authSessionStore->encryptSecret($password),
            'udid' => $udid,
            'reloginAccountId' => $reloginAccountId,
            'captcha' => $captchaConfig,
        ];
        if ($loginSessionId === null) {
            $loginSessionId = $this->authSessionStore->create($this->authSessionCache, $user, $data);
        } else {
            $this->authSessionStore->update($this->authSessionCache, $user, $loginSessionId, $data);
        }

        return new LoginStepResult(
            status: LoginStepResult::STATUS_CAPTCHA_REQUIRED,
            loginSessionId: $loginSessionId,
            captcha: $captchaConfig,
        );
    }

    private function deleteLoginSession(?string $loginSessionId): void
    {
        if ($loginSessionId !== null) {
            $this->authSessionStore->delete($this->authSessionCache, $loginSessionId);
        }
    }

    private function finalizeAccount(
        User $user,
        ElementaLoginResult $login,
        string $email,
        string $udid,
        ?ElementagamesAccount $reloginAccount,
    ): ElementagamesAccount {
        if ($reloginAccount !== null) {
            if ($reloginAccount->getUser()?->getId() !== $user->getId()) {
                throw new AccessDeniedException('Cannot re-login an account belonging to another user.');
            }
            if ($reloginAccount->getAccountUid() !== $login->passportId) {
                // The login ended the session of that passport on its previous device: when it is another stored
                // account of the user, it keeps the new session instead of being left with a dead one
                $other = $this->accountRepository->findOneBy(['user' => $user, 'accountUid' => $login->passportId]);
                if ($other !== null) {
                    $this->applyLogin($other, $login, $email, $udid);

                    throw new ElementagamesApiException(sprintf(
                        'These credentials are those of Elementa Games Account #%d, not Account #%d: Account #%d was logged in again instead, Account #%d is unchanged.',
                        $other->getId(),
                        $reloginAccount->getId(),
                        $other->getId(),
                        $reloginAccount->getId(),
                    ));
                }

                throw new ElementagamesApiException(sprintf(
                    'The logged-in Elementa Games account (passport %s) does not match Account #%d (passport %s).',
                    $login->passportId,
                    $reloginAccount->getId(),
                    $reloginAccount->getAccountUid(),
                ));
            }
            $account = $reloginAccount;
        } else {
            $account = $this->accountRepository->findOneBy(['user' => $user, 'accountUid' => $login->passportId]);
            if ($account === null) {
                $account = (new ElementagamesAccount())->setUser($user)->setAccountUid($login->passportId);
                $this->entityManager->persist($account);
            }
        }

        $this->applyLogin($account, $login, $email, $udid);

        try {
            $this->profileSyncService->syncProfiles($account);
        } catch (\Throwable $e) {
            $this->logger->warning('Elementa Games profile sync after login failed.', [
                'account_id' => $account->getId(),
                'error_class' => $e::class,
                'error_code' => $e->getCode(),
            ]);
        }

        return $account;
    }

    /**
     * Stores the session of a successful login on the account, with the device it was made from.
     */
    private function applyLogin(ElementagamesAccount $account, ElementaLoginResult $login, string $email, string $udid): void
    {
        $account
            ->setChannelToken($login->channelToken)
            ->setHeiToken($login->heiToken)
            ->setUdid($udid)
            ->setSdkUid($login->sdkUid)
            ->setEmail($email)
            ->setTokenExpiresAt($login->expiresAt)
            ->setTokenRefreshFailed(false)
            ->setLastTokenRefreshedAt($this->clock->now());

        $this->entityManager->flush();
    }

    /**
     * Same device as before when the account is known: one trusted device per account, and usually no captcha.
     *
     * A login replaces the session of its device, so a stored device is reused only when the login is certainly for
     * its own account (same email): a re-login typed with another email gets a new device, so that a different
     * passport (refused afterwards) cannot invalidate the session of the account being re-logged.
     */
    private function pickUdid(User $user, string $email, ?ElementagamesAccount $reloginAccount): string
    {
        if ($reloginAccount !== null) {
            $sameEmail = $reloginAccount->getEmail() !== null && self::normalizeEmail($reloginAccount->getEmail()) === $email;

            return $sameEmail && $reloginAccount->getUdid() !== null ? $reloginAccount->getUdid() : ElementaSdkClient::generateUdid();
        }

        return $this->accountRepository->findOneBy(['user' => $user, 'email' => $email])?->getUdid()
            ?? ElementaSdkClient::generateUdid();
    }

    /**
     * @return array<string, mixed>
     */
    private function getLoginSession(User $user, string $loginSessionId): array
    {
        $session = $this->authSessionStore->get($this->authSessionCache, $user, $loginSessionId);
        if ($session === null || empty($session['email']) || empty($session['password']) || empty($session['udid'])) {
            throw new BadRequestHttpException('Login session expired, please start again.');
        }

        return $session;
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
