<?php

namespace App\KurogamesBundle\Service;

use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Sdk\SdkToken;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Lock\LockFactory;

/**
 * Session of a Kuro Games account: gives the launcher oauth code of an account, renewing its tokens when needed.
 *
 * The access token (72 hours) is used as long as it is more than an hour from its expiry: older access tokens
 * stay valid after a renewal, so reads never need a lock. A renewal ("auto.lg", then "getToken.lg") returns a new
 * auto token and invalidates the previous one at once, so:
 * - it runs under a lock per account, and re-reads the account once the lock is held: a worker that waited for the
 *   lock would otherwise send the token that the other worker has just rotated, be refused, and flag a healthy
 *   account;
 * - the new auto token is flushed right after "auto.lg", before any other call and whatever else the answer
 *   holds: a lost auto token means a new login with the password.
 *
 * Never call it inside an open database transaction: the account would be re-read from the snapshot of the
 * transaction, and the rotated auto token would not be committed by the flush.
 *
 * Only a refusal of "auto.lg" (KurogamesAuthException) flags the account (token_refresh_failed): the auto token
 * is the session, and nothing but a new login brings it back. Any failure after a saved rotation (no code,
 * "getToken.lg" or the oauth code refused) leaves a working auto token behind: it is reported as
 * KurogamesUnavailableException and the next call tries again. An outage changes nothing either.
 *
 * A flagged account is never sent to "auto.lg" again: its access token is used until it expires, then every
 * call fails with KurogamesAuthException without reaching Kuro, until a new login clears the flag.
 */
class KurogamesSessionService
{
    /** The access token is renewed when it expires within this margin */
    public const int RENEW_MARGIN_SECONDS = 3600;

    private const float LOCK_TTL_SECONDS = 120.0;

    public function __construct(
        private readonly KurogamesSdkClient $sdkClient,
        private readonly EntityManagerInterface $entityManager,
        private readonly LockFactory $lockFactory,
        private readonly ClockInterface $clock,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getTokenLockKey(int $accountId): string
    {
        return 'kurogames_account_token_'.$accountId;
    }

    /**
     * One-time code for the launcher API (queryPlayerInfo, queryRole), renewing the tokens first when the access
     * token is missing or about to expire. An access token refused by Kuro is renewed once.
     *
     * @throws KurogamesAuthException        when the account needs a new login: its auto token has just been refused
     *                                       (the account is flagged), or it was flagged before and its access token
     *                                       no longer works (nothing is sent to "auto.lg")
     * @throws KurogamesUnavailableException when Kuro cannot be reached or refuses a call after a renewal: the
     *                                       account is left as it is
     * @throws KurogamesException
     */
    public function getOauthCode(KurogamesAccount $account): string
    {
        if (true === $account->isTokenRefreshFailed()) {
            return $this->getOauthCodeOfFlaggedAccount($account);
        }

        if (!$this->isAccessTokenUsable($account)) {
            $this->renew($account, false);
        }

        try {
            return $this->sdkClient->generateOauthCode((string) $account->getAccessToken(), (string) $account->getDeviceNum());
        } catch (KurogamesAuthException) {
            // Access token refused before its expiry: renew, unless another worker did while this one waited
            $refusedToken = $account->getAccessToken();
            $this->renew($account, false, $refusedToken);
        }

        try {
            return $this->sdkClient->generateOauthCode((string) $account->getAccessToken(), (string) $account->getDeviceNum());
        } catch (KurogamesAuthException $e) {
            // The auto token has just been accepted (or rotated by another worker): the session is not lost
            $this->logger->warning('Kuro Games refused a renewed access token.', ['account_id' => $account->getId(), 'code' => $e->getApiCode()]);

            throw new KurogamesUnavailableException('Kuro Games refused the renewed session. Please try again later.', $e->getApiCode());
        }
    }

    /**
     * Renews the tokens whatever the expiry of the access token (daily task keeping the auto token alive). When
     * another worker renewed the account while this one waited for the lock, that renewal is kept and no second
     * one is made. A flagged account is not renewed: only a new login (KurogamesAuthService) clears the flag.
     *
     * @throws KurogamesAuthException        when Kuro refuses the auto token (the account is flagged for a new login),
     *                                       or the account was already flagged (Kuro is not called)
     * @throws KurogamesUnavailableException when Kuro cannot be reached: the account is left as it is
     * @throws KurogamesException
     */
    public function refresh(KurogamesAccount $account): void
    {
        $this->renew($account, true);
    }

    /**
     * Stores a new access token on the account and clears the failure flag (no flush). Also used by the login,
     * once it has exchanged the code of a successful login.
     */
    public function applyToken(KurogamesAccount $account, SdkToken $token): void
    {
        // Doctrine DATETIME columns assume the app timezone, whatever the timezone of the clock
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone(date_default_timezone_get()));

        $account
            ->setAccessToken($token->accessToken)
            ->setTokenExpiresAt($now->modify(sprintf('+%d seconds', $token->expiresIn)))
            ->setLastTokenRefreshedAt($now)
            ->setTokenRefreshFailed(false);
    }

    public function isAccessTokenUsable(KurogamesAccount $account): bool
    {
        return $account->hasAccessTokenValidAt($this->clock->now()->modify(sprintf('+%d seconds', self::RENEW_MARGIN_SECONDS)));
    }

    /**
     * The auto token of a flagged account is dead: only its access token can still work, until it expires.
     */
    private function getOauthCodeOfFlaggedAccount(KurogamesAccount $account): string
    {
        if (!$account->hasAccessTokenValidAt($this->clock->now())) {
            throw new KurogamesAuthException();
        }

        return $this->sdkClient->generateOauthCode((string) $account->getAccessToken(), (string) $account->getDeviceNum());
    }

    /**
     * @param bool        $force              Renew even when the access token is still usable
     * @param string|null $refusedAccessToken Access token that Kuro has just refused: it is not usable, whatever its expiry
     */
    private function renew(KurogamesAccount $account, bool $force, #[\SensitiveParameter] ?string $refusedAccessToken = null): void
    {
        $autoTokenBeforeLock = $account->getAutoToken();

        $lock = $this->lockFactory->createLock(self::getTokenLockKey((int) $account->getId()), self::LOCK_TTL_SECONDS);
        $lock->acquire(true);

        try {
            // Another worker may have renewed the account while this one waited: read its tokens again
            $this->entityManager->refresh($account);

            $rotatedMeanwhile = $account->getAutoToken() !== $autoTokenBeforeLock;
            $accessTokenUsable = $this->isAccessTokenUsable($account) && $account->getAccessToken() !== $refusedAccessToken;
            // A forced renewal is skipped only when another worker has just made it
            if ($accessTokenUsable && (!$force || $rotatedMeanwhile)) {
                return;
            }

            // Flagged (maybe by the worker that held the lock): the auto token is dead, sending it again is useless
            if (true === $account->isTokenRefreshFailed()) {
                throw new KurogamesAuthException();
            }

            $deviceNum = (string) $account->getDeviceNum();
            try {
                $login = $this->sdkClient->autoLogin((string) $account->getAutoToken(), $deviceNum);
            } catch (KurogamesAuthException $e) {
                $this->flagRefreshFailed($account);

                throw $e;
            }

            // The previous auto token is now invalid: save the new one before anything else
            $account->setAutoToken($login->autoToken);
            $this->entityManager->flush();

            if (null === $login->code) {
                throw new KurogamesUnavailableException('Kuro Games did not return a login session. Please try again later.');
            }

            try {
                $token = $this->sdkClient->getToken($login->code, $deviceNum);
            } catch (KurogamesAuthException $e) {
                // The rotated auto token is saved and valid: this refusal says nothing about the session
                $this->logger->warning('Kuro Games refused the token exchange after a renewal.', ['account_id' => $account->getId(), 'code' => $e->getApiCode()]);

                throw new KurogamesUnavailableException('Kuro Games refused the renewed session. Please try again later.', $e->getApiCode());
            }

            $this->applyToken($account, $token);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
    }

    private function flagRefreshFailed(KurogamesAccount $account): void
    {
        $this->logger->warning('Kuro Games refused the auto token of an account: a new login is needed.', ['account_id' => $account->getId()]);

        $account->setTokenRefreshFailed(true);
        $this->entityManager->flush();
    }
}
