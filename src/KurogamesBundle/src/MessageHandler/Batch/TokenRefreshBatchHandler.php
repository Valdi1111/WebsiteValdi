<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Message\Batch\TokenRefreshBatchMessage;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesSessionService;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "token_refresh" task (daily): keeps the Kuro session of every account alive, and tells the user when it is lost.
 *
 * - Renewal: an account whose access token expires within 24 hours (or has none) is renewed with
 *   KurogamesSessionService::refresh(). Tokens last 72 hours, so each account is renewed about every two days,
 *   and its rotating auto token never goes unused. A flagged account is skipped: its auto token is dead, and
 *   asking again every day would only send Kuro a refused token until the user logs in.
 * - Notifications, on state transitions only (like the cookie refresh of HoYoverse): "log in again" the first
 *   time an account is found flagged (token_refresh_failed), "restored" once it is no longer flagged. The flag
 *   belongs to the session service, which also sets it during a reminder and clears it on a new login: so the
 *   transition is not read from this run alone, but from a marker ("token_failure_notified_{account}", no expiry)
 *   saved when the failure is notified and removed when the recovery is. This handler never changes the flag.
 * - An outage (KurogamesUnavailableException) or any unexpected error says nothing about the session: the account
 *   is left as it is, nothing is notified, and the next run tries again.
 *
 * Nothing is thrown, so one account never stops the others and Messenger never replays the whole batch.
 */
#[AsMessageHandler]
class TokenRefreshBatchHandler
{
    /** Accounts whose access token expires within this delay are renewed */
    public const int RENEW_WITHIN_SECONDS = 86400;

    public function __construct(
        private readonly KurogamesAccountRepository $accountRepository,
        private readonly KurogamesSessionService $sessionService,
        private readonly UnifiedNotificationService $notificationService,
        #[Target('kurogames.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getFailureNotifiedKey(int $accountId): string
    {
        return 'token_failure_notified_'.$accountId;
    }

    public function __invoke(TokenRefreshBatchMessage $message): void
    {
        $renewed = 0;
        foreach ($this->accountRepository->findAll() as $account) {
            $accountId = $account->getId();
            if (null === $accountId || '' === (string) $account->getAutoToken()) {
                continue;
            }

            try {
                if ($this->needsRenewal($account)) {
                    try {
                        $this->sessionService->refresh($account);
                        ++$renewed;
                    } catch (KurogamesAuthException) {
                        // Refused: the session service has flagged the account
                    }
                }

                $this->notifyTransition($account, $accountId);
            } catch (KurogamesUnavailableException $e) {
                $this->logger->warning(\sprintf('Token refresh skipped for account %d: %s', $accountId, $e->getMessage()));
            } catch (\Throwable $e) {
                $this->logger->error(\sprintf('Token refresh failed for account %d: %s', $accountId, $e->getMessage()), ['exception' => $e]);
            }
        }

        $this->logger->info(\sprintf('Batch [%s] completed: %d account(s) renewed.', static::class, $renewed));
    }

    private function needsRenewal(KurogamesAccount $account): bool
    {
        // The auto token of a flagged account is dead: only a new login brings the session back
        if (true === $account->isTokenRefreshFailed()) {
            return false;
        }

        $expiresAt = $account->getTokenExpiresAt();

        // Compared as instants: the stored time is in the application timezone, whatever the one of the clock
        return null === $account->getAccessToken()
            || null === $expiresAt
            || $expiresAt->getTimestamp() <= $this->clock->now()->getTimestamp() + self::RENEW_WITHIN_SECONDS;
    }

    private function notifyTransition(KurogamesAccount $account, int $accountId): void
    {
        $failed = true === $account->isTokenRefreshFailed();
        $key = self::getFailureNotifiedKey($accountId);
        if ($failed === $this->cache->hasItem($key)) {
            return;
        }

        $user = $account->getUser();
        if (null !== $user) {
            $this->notificationService->sendToUser($user, $this->createEmbed($account, $accountId, !$failed));
        }

        // Saved only once the notification is sent: a failed send is tried again by the next run
        if ($failed) {
            $this->cache->save($this->cache->getItem($key)->set(true));
        } else {
            $this->cache->deleteItem($key);
        }
    }

    private function createEmbed(KurogamesAccount $account, int $accountId, bool $recovered): UniversalEmbed
    {
        $name = $account->getEmail() ?? '#'.$accountId;

        return new UniversalEmbed()
            ->setTitle($recovered ? 'Kuro Games Session Restored' : 'Kuro Games Session Expired')
            ->setDescription($recovered
                ? \sprintf('The session of the Kuro Games account %s works again: reminders are back.', $name)
                : \sprintf('The session of the Kuro Games account %s could not be renewed. Log in again on the site: reminders are paused until then.', $name))
            ->setColor($recovered ? 0x57F287 : 0xED4245)
            ->setFooterText('Kuro Games account')
            ->setTimestamp($this->clock->now());
    }
}
