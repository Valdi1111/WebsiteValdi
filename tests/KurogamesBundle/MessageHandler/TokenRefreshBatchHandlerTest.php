<?php

namespace App\Tests\KurogamesBundle\MessageHandler;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Message\Batch\TokenRefreshBatchMessage;
use App\KurogamesBundle\MessageHandler\Batch\TokenRefreshBatchHandler;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesSessionService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Daily token refresh: which accounts are renewed, and the notifications on state transitions only. The session
 * service is a double that behaves like the real one (it flags a refused account, and clears the flag on success).
 */
class TokenRefreshBatchHandlerTest extends TestCase
{
    /** @var list<int> accounts refresh() was called for */
    private array $refreshed = [];

    /** @var array<int, \Throwable> account id => what refresh() throws */
    private array $failures = [];

    /** @var list<array{int, UniversalEmbed}> */
    private array $sent = [];

    private bool $notificationsDown = false;

    private MockClock $clock;

    private ArrayAdapter $cache;

    /** @var list<KurogamesAccount> */
    private array $accounts = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-29 03:00:00', 'UTC');
        $this->cache = new ArrayAdapter();
    }

    private function account(int $id, ?string $expiresIn = '+48 hours', bool $failed = false): KurogamesAccount
    {
        $account = (new KurogamesAccount())
            ->setUser(new User())
            ->setEmail("player{$id}@example.com")
            ->setAutoToken('AUTO-'.$id)
            ->setAccessToken('ACCESS-'.$id)
            ->setTokenExpiresAt(null !== $expiresIn ? $this->clock->now()->modify($expiresIn) : null)
            ->setTokenRefreshFailed($failed);
        (new \ReflectionProperty(KurogamesAccount::class, 'id'))->setValue($account, $id);

        return $this->accounts[] = $account;
    }

    private function runTask(): void
    {
        $repository = $this->createStub(KurogamesAccountRepository::class);
        $repository->method('findAll')->willReturn($this->accounts);

        $session = $this->createStub(KurogamesSessionService::class);
        $session->method('refresh')->willReturnCallback(function (KurogamesAccount $account): void {
            $id = (int) $account->getId();
            $this->refreshed[] = $id;
            $failure = $this->failures[$id] ?? null;
            if ($failure instanceof KurogamesAuthException) {
                $account->setTokenRefreshFailed(true);
            }
            if (null !== $failure) {
                throw $failure;
            }
            $account->setTokenExpiresAt($this->clock->now()->modify('+72 hours'))->setTokenRefreshFailed(false);
        });

        $notifier = $this->createStub(UnifiedNotificationService::class);
        $notifier->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed): void {
            if ($this->notificationsDown) {
                throw new \RuntimeException('Notification platform down.');
            }
            foreach ($this->accounts as $account) {
                if ($account->getUser() === $user) {
                    $this->sent[] = [(int) $account->getId(), $embed];
                }
            }
        });

        (new TokenRefreshBatchHandler($repository, $session, $notifier, $this->cache, $this->clock, new NullLogger()))(new TokenRefreshBatchMessage());
    }

    public function testOnlyTheAccountsAboutToExpireAreRenewed(): void
    {
        $this->account(1, '+48 hours');
        $this->account(2, '+24 hours');
        $this->account(3, '+1 hour');
        $this->account(4, '-2 days');
        $this->account(5, null);
        $this->account(6, '+48 hours')->setAccessToken(null);
        // No auto token: nothing to renew with
        (new \ReflectionProperty(KurogamesAccount::class, 'autoToken'))->setValue($this->account(7, '-1 day'), null);

        $this->runTask();

        $this->assertSame([2, 3, 4, 5, 6], $this->refreshed);
        $this->assertSame([], $this->sent);
    }

    public function testExpiryIsComparedAsAnInstantWhateverTheTimezones(): void
    {
        // Stored in another timezone than the clock, as Doctrine gives it: 03:30 UTC two days later
        $this->account(1)->setTokenExpiresAt(new \DateTimeImmutable('2026-12-01 12:30:00', new \DateTimeZone('Asia/Tokyo')));
        // 02:30 UTC the next day: within 24 hours
        $this->account(2)->setTokenExpiresAt(new \DateTimeImmutable('2026-11-30 11:30:00', new \DateTimeZone('Asia/Tokyo')));

        $this->runTask();

        $this->assertSame([2], $this->refreshed);
    }

    public function testFirstRefusalIsNotifiedOnceThenTheRecoveryOnce(): void
    {
        $account = $this->account(1, '+1 hour');
        $this->failures[1] = new KurogamesAuthException();

        $this->runTask();
        $this->assertCount(1, $this->sent);
        $this->assertSame('Kuro Games Session Expired', $this->sent[0][1]->getTitle());
        $this->assertStringContainsString('Log in again', (string) $this->sent[0][1]->getDescription());
        // The message goes to a Discord channel shared by all the users: never the email of the account
        $this->assertStringContainsString('account #1 ', (string) $this->sent[0][1]->getDescription());
        $this->assertStringNotContainsString('@', (string) $this->sent[0][1]->getDescription());
        $this->assertTrue($account->isTokenRefreshFailed());

        // Flagged: the following days Kuro is not asked again, and nothing is notified again
        $this->runTask();
        $this->runTask();
        $this->assertCount(1, $this->sent);
        $this->assertSame([1], $this->refreshed);

        // The user logs in again on the site: the login clears the flag
        $account->setTokenRefreshFailed(false)->setTokenExpiresAt($this->clock->now()->modify('+72 hours'));
        $this->runTask();
        $this->assertCount(2, $this->sent);
        $this->assertSame('Kuro Games Session Restored', $this->sent[1][1]->getTitle());
        $this->assertSame([1], $this->refreshed);

        $this->runTask();
        $this->assertCount(2, $this->sent);
    }

    /**
     * A flagged account with an expired access token would be renewed every day: its dead auto token is never sent.
     */
    public function testFlaggedAccountIsNeverRenewedButStillNotified(): void
    {
        $this->account(1, '-1 day', true);
        $this->account(2, null, true);

        $this->runTask();
        $this->runTask();

        $this->assertSame([], $this->refreshed);
        $this->assertSame([1, 2], array_column($this->sent, 0));
        $this->assertSame('Kuro Games Session Expired', $this->sent[0][1]->getTitle());
    }

    public function testAccountFlaggedByAReminderIsNotifiedAndItsNewLoginToo(): void
    {
        // Flagged by getOauthCode() during a stamina check, before this task ever saw a failure
        $account = $this->account(1, '+48 hours', true);
        $this->failures[1] = new KurogamesAuthException();

        $this->runTask();
        $this->assertSame([], $this->refreshed);
        $this->assertCount(1, $this->sent);
        $this->assertSame('Kuro Games Session Expired', $this->sent[0][1]->getTitle());

        // The user logs in again on the site: the login clears the flag
        $account->setTokenRefreshFailed(false);
        $this->runTask();
        $this->assertSame([], $this->refreshed);
        $this->assertCount(2, $this->sent);
        $this->assertSame('Kuro Games Session Restored', $this->sent[1][1]->getTitle());
    }

    public function testOutageChangesNothingAndNotifiesNothing(): void
    {
        $healthy = $this->account(1, '+1 hour');
        $flagged = $this->account(2, '-1 day', true);
        $this->cache->save($this->cache->getItem(TokenRefreshBatchHandler::getFailureNotifiedKey(2))->set(true));
        $this->failures = [1 => new KurogamesUnavailableException(), 2 => new KurogamesUnavailableException()];

        $this->runTask();

        // The flagged account is not even asked
        $this->assertSame([1], $this->refreshed);
        $this->assertSame([], $this->sent);
        $this->assertFalse($healthy->isTokenRefreshFailed());
        $this->assertTrue($flagged->isTokenRefreshFailed());
        $this->assertTrue($this->cache->hasItem(TokenRefreshBatchHandler::getFailureNotifiedKey(2)));
        $this->assertFalse($this->cache->hasItem(TokenRefreshBatchHandler::getFailureNotifiedKey(1)));
    }

    public function testOneAccountNeverStopsTheOthers(): void
    {
        $this->account(1, '+1 hour');
        $this->account(2, '+1 hour');
        $this->account(3, '+1 hour');
        $this->failures = [1 => new KurogamesException('Kuro Games request failed.'), 2 => new KurogamesAuthException()];

        $this->runTask();

        $this->assertSame([1, 2, 3], $this->refreshed);
        $this->assertSame([2], array_column($this->sent, 0));
    }

    public function testFailedNotificationIsSentByTheNextRun(): void
    {
        $this->account(1, '+1 hour');
        $this->failures[1] = new KurogamesAuthException();
        $this->notificationsDown = true;

        $this->runTask();
        $this->assertSame([], $this->sent);

        $this->notificationsDown = false;
        $this->runTask();
        $this->assertCount(1, $this->sent);
    }
}
