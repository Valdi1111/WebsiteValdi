<?php

namespace App\KurogamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Service\AuthSessionStore;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Exception\KurogamesCaptchaRequiredException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Auth\KurogamesLoginStepResult;
use App\KurogamesBundle\Model\Sdk\SdkLoginResult;
use App\KurogamesBundle\Model\Sdk\SdkToken;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Kuro Games account login: email + password through the launcher SDK, with a GeeTest v4 captcha step when Kuro
 * asks for one (on a risk basis; never observed: the development and production logins share one residential IP).
 *
 * The password only travels to the SDK. While a captcha is pending it waits encrypted in the login session
 * (10 minutes); it is never stored on the account, which keeps tokens only.
 *
 * Nothing is written before every Kuro call of the login has succeeded: a refusal, an outage or a re-login with
 * another Kuro account leaves the accounts untouched.
 *
 * The login of an existing account shares the lock of the token renewals (KurogamesSessionService): a re-login
 * holds it from before "emailPwd.lg" until its tokens are written, a login deduplicated by its Kuro account id
 * from the moment that id is known. The account is re-read once the lock is held, so what a renewal has just
 * written (a rotated auto token, the failure flag) is the state the login replaces. While a captcha is pending
 * the lock is not held: it is taken again when the login resumes.
 *
 * (user, account_uid) is unique: two first logins of the same Kuro account at the same time end in one row, the
 * second one updating the row of the first.
 *
 * Logs only carry ids and numeric statuses: never the email, the password, a token or a response body.
 */
class KurogamesAuthService
{
    private const int SESSION_TTL = 600;
    /** A login is two Kuro calls with 20-second timeouts, then one write */
    private const float LOCK_TTL_SECONDS = 90.0;

    /** Fields of a GeeTest v4 validate result that the SDK expects */
    private const array CAPTCHA_KEYS = ['captcha_output', 'gen_time', 'lot_number', 'pass_token'];

    public function __construct(
        private readonly KurogamesSdkClient $sdkClient,
        private readonly KurogamesSessionService $sessionService,
        private readonly KurogamesProfileSyncService $profileSyncService,
        private readonly KurogamesAccountRepository $accountRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ManagerRegistry $managerRegistry,
        private readonly AuthSessionStore $authSessionStore,
        #[Target('kurogames.auth_session.cache')]
        private readonly CacheItemPoolInterface $authSessionCache,
        private readonly LockFactory $lockFactory,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Starts a login (new account, or re-login of $reloginAccount with its own device number).
     *
     * @throws KurogamesException            when Kuro refuses the login (422) or the account does not match (422)
     * @throws KurogamesUnavailableException when Kuro cannot be reached (502)
     */
    public function startLogin(
        User $user,
        string $email,
        #[\SensitiveParameter]
        string $password,
        ?KurogamesAccount $reloginAccount = null,
    ): KurogamesLoginStepResult {
        self::assertOwner($user, $reloginAccount);

        // The device number is fixed per account: a re-login keeps it
        $deviceNum = $reloginAccount?->getDeviceNum() ?: KurogamesSdkClient::generateDeviceNum();

        return $this->attemptLogin($user, trim($email), $password, $deviceNum, $reloginAccount);
    }

    /**
     * Sends the pending login again with the solved captcha.
     *
     * @param array<string, mixed> $geetestPayload GeeTest v4 validate result (captcha_output, gen_time, lot_number, pass_token)
     */
    public function submitCaptcha(User $user, string $loginSessionId, array $geetestPayload): KurogamesLoginStepResult
    {
        $session = $this->loadSessionOrFail($user, $loginSessionId);
        $captcha = self::buildCaptchaPayload($geetestPayload);

        try {
            $reloginAccount = null;
            if (!empty($session['reloginAccountId'])) {
                $reloginAccount = $this->accountRepository->find((int) $session['reloginAccountId']);
                if (null === $reloginAccount) {
                    throw new KurogamesException('Target account for re-login was not found.', null, Response::HTTP_NOT_FOUND);
                }
                self::assertOwner($user, $reloginAccount);
            }

            $result = $this->attemptLogin(
                $user,
                (string) ($session['email'] ?? ''),
                $this->authSessionStore->decryptSecret((string) ($session['encryptedPassword'] ?? '')),
                (string) ($session['deviceNum'] ?? ''),
                $reloginAccount,
                $captcha,
                $loginSessionId,
            );
        } catch (KurogamesUnavailableException $e) {
            // An outage says nothing about the login: the session stays, the user can try again
            throw $e;
        } catch (\Throwable $e) {
            $this->authSessionStore->delete($this->authSessionCache, $loginSessionId);

            throw $e;
        }

        if (LoginStepResult::STATUS_AUTHENTICATED === $result->getStatus()) {
            $this->authSessionStore->delete($this->authSessionCache, $loginSessionId);
        }

        return $result;
    }

    /**
     * Captcha configuration of a pending login, for the GeeTest iframe.
     *
     * @return array<string, mixed>
     */
    public function getSessionCaptchaConfig(User $user, string $loginSessionId): array
    {
        $captcha = $this->loadSessionOrFail($user, $loginSessionId)['captcha'] ?? null;
        if (!\is_array($captcha) || [] === $captcha) {
            throw new KurogamesException('No active captcha challenge found for this session.', null, Response::HTTP_BAD_REQUEST);
        }

        return $captcha;
    }

    /**
     * Account that a successful login of the Kuro account $accountUid ("cuid") must update: the re-login target,
     * or the account of the user already linked to that Kuro account (deduplication). Null for a new account.
     *
     * @throws KurogamesException when the re-login target belongs to another Kuro account (422)
     */
    public function findAccountForLogin(User $user, string $accountUid, ?KurogamesAccount $reloginAccount = null): ?KurogamesAccount
    {
        if (null === $reloginAccount) {
            return $this->accountRepository->findOneBy(['user' => $user, 'accountUid' => $accountUid]);
        }

        self::assertOwner($user, $reloginAccount);

        $existingUid = $reloginAccount->getAccountUid();
        if (null !== $existingUid && $existingUid !== $accountUid) {
            throw new KurogamesException(sprintf('The logged-in Kuro Games account (UID %s) does not match existing Account #%d (UID %s).', $accountUid, $reloginAccount->getId(), $existingUid));
        }

        return $reloginAccount;
    }

    /**
     * One login attempt: "emailPwd.lg", then "getToken.lg", then the account is saved and its game profiles are
     * synced. A captcha request opens (or refreshes) the login session instead.
     *
     * @param array{captcha_output: string, gen_time: string, lot_number: string, pass_token: string}|null $captcha
     */
    private function attemptLogin(
        User $user,
        string $email,
        #[\SensitiveParameter]
        string $password,
        string $deviceNum,
        ?KurogamesAccount $reloginAccount,
        #[\SensitiveParameter]
        ?array $captcha = null,
        ?string $loginSessionId = null,
    ): KurogamesLoginStepResult {
        // A re-login holds the renewal lock of its account from the first Kuro call to the write
        $lock = null !== $reloginAccount ? $this->lockAccount($reloginAccount) : null;

        try {
            try {
                $login = $this->sdkClient->emailLogin($email, $password, $deviceNum, $captcha);
            } catch (KurogamesCaptchaRequiredException) {
                return $this->captchaRequiredResult($user, $email, $password, $deviceNum, $reloginAccount, $loginSessionId);
            } catch (KurogamesUnavailableException $e) {
                throw $e;
            } catch (KurogamesException $e) {
                throw $this->loginRefused($e);
            }

            // Checked before anything is written: a re-login with another Kuro account saves nothing
            $existingAccount = $this->findAccountForLogin($user, $login->cuid, $reloginAccount);
            if (null !== $existingAccount && null === $lock) {
                // Account found by its Kuro id: locked as soon as it is known
                $lock = $this->lockAccount($existingAccount);
            }

            try {
                $token = $this->sdkClient->getToken($login->code, $deviceNum);
            } catch (KurogamesUnavailableException $e) {
                throw $e;
            } catch (KurogamesException $e) {
                throw $this->loginRefused($e);
            }

            [$account, $created] = $this->saveSession($user, $existingAccount, $login, $token, $deviceNum, $email);
        } finally {
            $lock?->release();
        }

        // Outside the lock: the sync asks the session service for an oauth code
        try {
            $this->profileSyncService->syncProfiles($account);
        } catch (\Throwable $e) {
            // The account stays saved and can be synced again later
            $this->logger->warning('Kuro Games profile sync after login failed.', [
                'account_id' => $account->getId(),
                'error' => $e::class,
                'code' => $e instanceof KurogamesException ? $e->getApiCode() : null,
            ]);
        }

        return new KurogamesLoginStepResult(
            status: LoginStepResult::STATUS_AUTHENTICATED,
            account: $account,
            message: 'Kuro Games account authenticated.',
            created: $created,
        );
    }

    /**
     * Takes the token renewal lock of a stored account (waiting for a running renewal), then reads the account
     * again: the renewal may have rotated its auto token or flagged it, and Doctrine would not write a flag that
     * it believes unchanged.
     */
    private function lockAccount(KurogamesAccount $account): SharedLockInterface
    {
        $lock = $this->lockFactory->createLock(KurogamesSessionService::getTokenLockKey((int) $account->getId()), self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            $this->entityManager->refresh($account);
        } catch (\Throwable $e) {
            $lock->release();

            throw $e;
        }

        return $lock;
    }

    /**
     * Stores the session of a completed login on $account (a new one when null) and saves it. The caller holds the
     * lock of an existing account.
     *
     * @return array{KurogamesAccount, bool} The saved account, and whether this login created it
     */
    private function saveSession(
        User $user,
        ?KurogamesAccount $account,
        SdkLoginResult $login,
        SdkToken $token,
        string $deviceNum,
        string $email,
    ): array {
        self::assertOwner($user, $account);

        $created = null === $account;
        if ($created) {
            $account = (new KurogamesAccount())->setUser($user);
            $this->entityManager->persist($account);
        }
        $this->applySession($account, $login, $token, $deviceNum, $email);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            if (!$created) {
                throw $e;
            }

            return [$this->saveSessionOnConcurrentAccount($user, $login, $token, $deviceNum, $email, $e), false];
        }

        return [$account, $created];
    }

    /**
     * Another first login of the same Kuro account inserted its row between the lookup and the flush: the unique
     * index (user, account_uid) refused this one. The failed flush has closed the entity manager, so it is reset,
     * and the row of the other login is read again and updated with this session (the latest login wins).
     */
    private function saveSessionOnConcurrentAccount(
        User $user,
        SdkLoginResult $login,
        SdkToken $token,
        string $deviceNum,
        string $email,
        UniqueConstraintViolationException $violation,
    ): KurogamesAccount {
        $this->managerRegistry->resetManager();

        // By id: the user of the request is detached from the new entity manager
        $account = $this->accountRepository->findOneBy(['user' => $user->getId(), 'accountUid' => $login->cuid]);
        if (null === $account) {
            throw $violation;
        }
        $this->logger->notice('Kuro Games account created by a concurrent login: updated in place.', ['account_id' => $account->getId()]);

        $lock = $this->lockAccount($account);
        try {
            $this->applySession($account, $login, $token, $deviceNum, $email);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }

        return $account;
    }

    private function applySession(KurogamesAccount $account, SdkLoginResult $login, SdkToken $token, string $deviceNum, string $email): void
    {
        $account
            ->setAccountUid($login->cuid)
            ->setEmail('' !== $email ? $email : null)
            ->setDeviceNum($deviceNum)
            ->setAutoToken($login->autoToken);
        // Clears the failure flag
        $this->sessionService->applyToken($account, $token);
    }

    private function captchaRequiredResult(
        User $user,
        string $email,
        #[\SensitiveParameter]
        string $password,
        string $deviceNum,
        ?KurogamesAccount $reloginAccount,
        ?string $loginSessionId,
    ): KurogamesLoginStepResult {
        // Kuro sends no challenge: the widget only needs the captcha id of the game
        $captchaConfig = [
            'version' => 4,
            'use_v4' => true,
            'captcha_id' => KurogamesCaptchaRequiredException::CAPTCHA_ID,
        ];

        $sessionData = [
            'reloginAccountId' => $reloginAccount?->getId(),
            'email' => $email,
            'encryptedPassword' => $this->authSessionStore->encryptSecret($password),
            'deviceNum' => $deviceNum,
            'captcha' => $captchaConfig,
        ];

        if (null === $loginSessionId) {
            $loginSessionId = $this->authSessionStore->create($this->authSessionCache, $user, $sessionData, self::SESSION_TTL);
        } else {
            $this->authSessionStore->update($this->authSessionCache, $user, $loginSessionId, $sessionData, self::SESSION_TTL);
        }

        return new KurogamesLoginStepResult(
            status: LoginStepResult::STATUS_CAPTCHA_REQUIRED,
            loginSessionId: $loginSessionId,
            captcha: $captchaConfig,
            message: 'Please complete the security verification.',
        );
    }

    /**
     * Refusal of a login call, as a 422 whatever the SDK status: the codes of a wrong email or password are not
     * known, and "codes 20000" (409 for a stored session) here only means that the login did not go through.
     */
    private function loginRefused(KurogamesException $e): KurogamesException
    {
        $code = $e->getApiCode();
        $this->logger->notice('Kuro Games refused a login.', ['code' => $code]);

        return new KurogamesException(
            null !== $code
                ? sprintf('Kuro Games refused the login (code %d). Check the email and the password, then try again.', $code)
                : 'Kuro Games refused the login. Check the email and the password, then try again.',
            $code,
        );
    }

    /**
     * @param array<string, mixed> $geetestPayload
     *
     * @return array{captcha_output: string, gen_time: string, lot_number: string, pass_token: string}
     */
    private static function buildCaptchaPayload(array $geetestPayload): array
    {
        $captcha = [];
        foreach (self::CAPTCHA_KEYS as $key) {
            $value = \is_scalar($geetestPayload[$key] ?? null) ? trim((string) $geetestPayload[$key]) : '';
            if ('' === $value) {
                throw new KurogamesException(sprintf('Missing required GeeTest field "%s" in captcha payload.', $key), null, Response::HTTP_BAD_REQUEST);
            }
            $captcha[$key] = $value;
        }

        return $captcha;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadSessionOrFail(User $user, string $loginSessionId): array
    {
        $session = $this->authSessionStore->get($this->authSessionCache, $user, $loginSessionId);
        if (null === $session || empty($session['email']) || empty($session['encryptedPassword']) || empty($session['deviceNum'])) {
            throw new KurogamesException('Login session expired or invalid. Please start again.');
        }

        return $session;
    }

    private static function assertOwner(User $user, ?KurogamesAccount $account): void
    {
        if (null !== $account && $account->getUser() !== $user) {
            throw new AccessDeniedException('Cannot re-login an account belonging to another user.');
        }
    }
}
