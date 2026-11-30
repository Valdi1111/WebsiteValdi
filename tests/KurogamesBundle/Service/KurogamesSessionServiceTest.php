<?php

namespace App\Tests\KurogamesBundle\Service;

use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Sdk\SdkAutoLoginResult;
use App\KurogamesBundle\Model\Sdk\SdkToken;
use App\KurogamesBundle\Service\KurogamesSessionService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

class KurogamesSessionServiceTest extends TestCase
{
    private const string DEVICE = '3F2504E0-4F89-11D3-9A0C-0305E82C3301';
    private const string NOW = '2026-11-28 12:00:00';

    private KurogamesSdkClient&MockObject $sdkClient;
    private EntityManagerInterface&Stub $entityManager;
    private LockFactory $lockFactory;
    private MockClock $clock;

    /** Ordered trace of SDK calls and flushes, with the tokens the account held at each flush */
    private array $trace = [];

    /** Row of the account in the database, as another worker may have left it: applied by EntityManager::refresh() */
    private ?\Closure $databaseState = null;

    protected function setUp(): void
    {
        $this->trace = [];
        $this->databaseState = null;
        $this->clock = new MockClock(new \DateTimeImmutable(self::NOW));
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->sdkClient = $this->createMock(KurogamesSdkClient::class);
        $this->entityManager = $this->createStub(EntityManagerInterface::class);

        $this->entityManager->method('refresh')->willReturnCallback(function (KurogamesAccount $account): void {
            $this->trace[] = 'refresh';
            // The row is read while the token lock is held
            $this->assertFalse($this->lockFactory->createLock(KurogamesSessionService::getTokenLockKey(7))->acquire(), 'The account must be re-read under the lock');
            if (null !== $this->databaseState) {
                ($this->databaseState)($account);
            }
        });
        $this->entityManager->method('flush')->willReturnCallback(function (): void {
            $this->trace[] = 'flush';
        });
    }

    private function createService(): KurogamesSessionService
    {
        return new KurogamesSessionService($this->sdkClient, $this->entityManager, $this->lockFactory, $this->clock, new NullLogger());
    }

    private function createAccount(?string $accessToken, ?string $expiresAt, string $autoToken = 'AUTO-1'): KurogamesAccount
    {
        $account = (new KurogamesAccount())
            ->setAutoToken($autoToken)
            ->setAccessToken($accessToken)
            ->setTokenExpiresAt(null !== $expiresAt ? new \DateTimeImmutable($expiresAt) : null)
            ->setDeviceNum(self::DEVICE);
        (new \ReflectionProperty(KurogamesAccount::class, 'id'))->setValue($account, 7);

        return $account;
    }

    /**
     * auto.lg returns AUTO-2 and getToken ACCESS-2 (72 hours), tracing the calls.
     */
    private function expectRenewal(string $expectedAutoToken = 'AUTO-1'): void
    {
        $this->sdkClient->expects($this->once())->method('autoLogin')->with($expectedAutoToken, self::DEVICE)->willReturnCallback(function (): SdkAutoLoginResult {
            $this->trace[] = 'autoLogin';

            return new SdkAutoLoginResult('AUTO-2', 'LOGIN-CODE', '502000001');
        });
        $this->sdkClient->expects($this->once())->method('getToken')->with('LOGIN-CODE', self::DEVICE)->willReturnCallback(function (): SdkToken {
            $this->trace[] = 'getToken';

            return new SdkToken('ACCESS-2', 259200);
        });
    }

    private function assertLockReleased(): void
    {
        $this->assertTrue($this->lockFactory->createLock(KurogamesSessionService::getTokenLockKey(7))->acquire(), 'The token lock must be released');
    }

    public function testUsesTheAccessTokenWhileItIsMoreThanAnHourFromExpiry(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 13:00:01');

        $this->sdkClient->expects($this->never())->method('autoLogin');
        $this->sdkClient->expects($this->never())->method('getToken');
        $this->sdkClient->expects($this->once())->method('generateOauthCode')->with('ACCESS-1', self::DEVICE)->willReturn('OAUTH-CODE');

        $this->assertSame('OAUTH-CODE', $this->createService()->getOauthCode($account));
        // No lock, no database read on the common path
        $this->assertSame([], $this->trace);
    }

    public function testRenewsUnderLockWhenTheAccessTokenIsAboutToExpire(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 13:00:00');
        $this->expectRenewal();
        $this->sdkClient->expects($this->once())->method('generateOauthCode')->with('ACCESS-2', self::DEVICE)->willReturn('OAUTH-CODE');

        $this->assertSame('OAUTH-CODE', $this->createService()->getOauthCode($account));

        // The rotated auto token is flushed before getToken, the access token right after it
        $this->assertSame(['refresh', 'autoLogin', 'flush', 'getToken', 'flush'], $this->trace);
        $this->assertSame('AUTO-2', $account->getAutoToken());
        $this->assertSame('ACCESS-2', $account->getAccessToken());
        $this->assertSame('2026-12-01 12:00:00', $account->getTokenExpiresAt()?->format('Y-m-d H:i:s'));
        $this->assertSame(self::NOW, $account->getLastTokenRefreshedAt()?->format('Y-m-d H:i:s'));
        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertLockReleased();
    }

    public function testRenewsAnAccountWithoutAccessToken(): void
    {
        $account = $this->createAccount(null, null);
        $this->expectRenewal();
        $this->sdkClient->method('generateOauthCode')->willReturn('OAUTH-CODE');

        $this->assertSame('OAUTH-CODE', $this->createService()->getOauthCode($account));
        $this->assertSame('ACCESS-2', $account->getAccessToken());
        $this->assertFalse($account->isTokenRefreshFailed());
    }

    /**
     * Two workers find the access token expired: the second one waits for the lock while the first one rotates
     * the auto token. Once it holds the lock it must read the account again and use the tokens of the first
     * worker: sending its stale auto token would be refused (20000) and flag a healthy account.
     */
    public function testStaleAutoTokenAfterWaitingForTheLockIsNeverSent(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00', 'AUTO-STALE');
        $this->databaseState = static function (KurogamesAccount $account): void {
            $account
                ->setAutoToken('AUTO-ROTATED')
                ->setAccessToken('ACCESS-ROTATED')
                ->setTokenExpiresAt(new \DateTimeImmutable('2026-12-01 11:59:58'))
                ->setLastTokenRefreshedAt(new \DateTimeImmutable('2026-11-28 11:59:58'));
        };

        $this->sdkClient->expects($this->never())->method('autoLogin');
        $this->sdkClient->expects($this->never())->method('getToken');
        $this->sdkClient->expects($this->once())->method('generateOauthCode')->with('ACCESS-ROTATED', self::DEVICE)->willReturn('OAUTH-CODE');

        $this->assertSame('OAUTH-CODE', $this->createService()->getOauthCode($account));

        $this->assertSame(['refresh'], $this->trace);
        $this->assertSame('AUTO-ROTATED', $account->getAutoToken());
        $this->assertNotTrue($account->isTokenRefreshFailed());
        $this->assertLockReleased();
    }

    /**
     * The other worker saved its new auto token but its getToken failed: the account read under the lock still
     * has no usable access token, so the renewal goes on, with the auto token read from the database.
     */
    public function testRenewalUsesTheAutoTokenReadUnderTheLock(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00', 'AUTO-STALE');
        $this->databaseState = static function (KurogamesAccount $account): void {
            $account->setAutoToken('AUTO-1');
        };
        $this->expectRenewal('AUTO-1');
        $this->sdkClient->method('generateOauthCode')->willReturn('OAUTH-CODE');

        $this->createService()->getOauthCode($account);

        $this->assertSame('AUTO-2', $account->getAutoToken());
    }

    public function testRefusedAutoTokenFlagsTheAccount(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00');
        $this->sdkClient->expects($this->once())->method('autoLogin')->willThrowException(new KurogamesAuthException());
        $this->sdkClient->expects($this->never())->method('getToken');
        $this->sdkClient->expects($this->never())->method('generateOauthCode');

        try {
            $this->createService()->getOauthCode($account);
            $this->fail('The refusal must be reported');
        } catch (KurogamesAuthException) {
        }

        $this->assertTrue($account->isTokenRefreshFailed());
        $this->assertSame(['refresh', 'flush'], $this->trace);
        // Nothing else changed
        $this->assertSame('AUTO-1', $account->getAutoToken());
        $this->assertSame('ACCESS-1', $account->getAccessToken());
        $this->assertLockReleased();
    }

    public function testOutageChangesNothing(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00');
        $this->sdkClient->expects($this->once())->method('autoLogin')->willThrowException(new KurogamesUnavailableException());

        try {
            $this->createService()->getOauthCode($account);
            $this->fail('The outage must be reported');
        } catch (KurogamesUnavailableException) {
        }

        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertSame(['refresh'], $this->trace);
        $this->assertSame('AUTO-1', $account->getAutoToken());
        $this->assertLockReleased();
    }

    /**
     * auto.lg has already invalidated the previous auto token: the new one must be saved even when the
     * following getToken fails.
     */
    public function testRotatedAutoTokenIsSavedWhenGetTokenFails(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00');
        $this->sdkClient->expects($this->once())->method('autoLogin')->willReturnCallback(function (): SdkAutoLoginResult {
            $this->trace[] = 'autoLogin';

            return new SdkAutoLoginResult('AUTO-2', 'LOGIN-CODE', '502000001');
        });
        $this->sdkClient->expects($this->once())->method('getToken')->willReturnCallback(function () use ($account): never {
            // Already flushed with the new auto token when getToken is called
            $this->assertSame(['refresh', 'autoLogin', 'flush'], $this->trace);
            $this->assertSame('AUTO-2', $account->getAutoToken());

            throw new KurogamesUnavailableException();
        });

        try {
            $this->createService()->getOauthCode($account);
            $this->fail('The outage must be reported');
        } catch (KurogamesUnavailableException) {
        }

        $this->assertSame('AUTO-2', $account->getAutoToken());
        $this->assertSame('ACCESS-1', $account->getAccessToken());
        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertLockReleased();
    }

    public function testAccessTokenRefusedBeforeItsExpiryIsRenewedOnce(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-30 12:00:00');
        $this->expectRenewal();
        $calls = [];
        $this->sdkClient->expects($this->exactly(2))->method('generateOauthCode')->willReturnCallback(static function (string $accessToken) use (&$calls): string {
            $calls[] = $accessToken;

            return 'ACCESS-1' === $accessToken ? throw new KurogamesAuthException() : 'OAUTH-CODE';
        });

        $this->assertSame('OAUTH-CODE', $this->createService()->getOauthCode($account));
        $this->assertSame(['ACCESS-1', 'ACCESS-2'], $calls);
        $this->assertFalse($account->isTokenRefreshFailed());
    }

    /**
     * The auto token has just been accepted: a refused oauth code is not a lost session.
     */
    public function testAccessTokenRefusedAfterARenewalDoesNotFlagTheAccount(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-30 12:00:00');
        $this->expectRenewal();
        $this->sdkClient->expects($this->exactly(2))->method('generateOauthCode')->willThrowException(new KurogamesAuthException());

        try {
            $this->createService()->getOauthCode($account);
            $this->fail('The refusal must be reported');
        } catch (KurogamesUnavailableException $e) {
            $this->assertSame(20000, $e->getApiCode());
        }

        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertSame('AUTO-2', $account->getAutoToken());
    }

    /**
     * auto.lg without "code": the rotated auto token is saved first, and the account is not flagged.
     */
    public function testRotatedAutoTokenIsSavedWhenTheCodeIsMissing(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00');
        $this->sdkClient->expects($this->once())->method('autoLogin')->willReturnCallback(function (): SdkAutoLoginResult {
            $this->trace[] = 'autoLogin';

            return new SdkAutoLoginResult('AUTO-2');
        });
        $this->sdkClient->expects($this->never())->method('getToken');
        $this->sdkClient->expects($this->never())->method('generateOauthCode');

        try {
            $this->createService()->getOauthCode($account);
            $this->fail('The missing code must be reported');
        } catch (KurogamesUnavailableException) {
        }

        $this->assertSame(['refresh', 'autoLogin', 'flush'], $this->trace);
        $this->assertSame('AUTO-2', $account->getAutoToken());
        $this->assertSame('ACCESS-1', $account->getAccessToken());
        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertLockReleased();
    }

    /**
     * getToken.lg refused after the rotation was saved: the new auto token works, the account is healthy.
     */
    public function testRefusedTokenExchangeAfterASavedRotationDoesNotFlagTheAccount(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00');
        $this->sdkClient->expects($this->once())->method('autoLogin')->willReturn(new SdkAutoLoginResult('AUTO-2', 'LOGIN-CODE'));
        $this->sdkClient->expects($this->once())->method('getToken')->willThrowException(new KurogamesAuthException());

        try {
            $this->createService()->refresh($account);
            $this->fail('The refusal must be reported');
        } catch (KurogamesUnavailableException $e) {
            $this->assertSame(20000, $e->getApiCode());
        }

        $this->assertSame('AUTO-2', $account->getAutoToken());
        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertSame(['refresh', 'flush'], $this->trace);
        $this->assertLockReleased();
    }

    public function testFlaggedAccountUsesItsAccessTokenUntilItExpiresWithoutRenewing(): void
    {
        // Within the renewal margin, but not expired yet
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00')->setTokenRefreshFailed(true);
        $this->sdkClient->expects($this->never())->method('autoLogin');
        $this->sdkClient->expects($this->once())->method('generateOauthCode')->with('ACCESS-1', self::DEVICE)->willReturn('OAUTH-CODE');

        $this->assertSame('OAUTH-CODE', $this->createService()->getOauthCode($account));
        $this->assertTrue($account->isTokenRefreshFailed());
        $this->assertSame([], $this->trace);
    }

    public function testFlaggedAccountWithARefusedAccessTokenIsNotRenewed(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-30 12:00:00')->setTokenRefreshFailed(true);
        $this->sdkClient->expects($this->never())->method('autoLogin');
        $this->sdkClient->expects($this->once())->method('generateOauthCode')->willThrowException(new KurogamesAuthException());

        $this->expectException(KurogamesAuthException::class);
        $this->createService()->getOauthCode($account);
    }

    public function testFlaggedAccountWithAnExpiredAccessTokenNeverCallsKuro(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 11:59:59')->setTokenRefreshFailed(true);
        $this->sdkClient->expects($this->never())->method($this->anything());

        try {
            $this->createService()->getOauthCode($account);
            $this->fail('A new login is needed');
        } catch (KurogamesAuthException) {
        }

        $this->assertSame([], $this->trace);
    }

    public function testRefreshNeverSendsTheAutoTokenOfAFlaggedAccount(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00')->setTokenRefreshFailed(true);
        $this->sdkClient->expects($this->never())->method($this->anything());

        try {
            $this->createService()->refresh($account);
            $this->fail('A new login is needed');
        } catch (KurogamesAuthException) {
        }

        $this->assertSame(['refresh'], $this->trace);
        $this->assertLockReleased();
    }

    /**
     * The worker that held the lock was refused and flagged the account: the one that waited must not send the
     * same dead auto token.
     */
    public function testAccountFlaggedWhileWaitingForTheLockIsNotRenewed(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00');
        $this->databaseState = static function (KurogamesAccount $account): void {
            $account->setTokenRefreshFailed(true);
        };
        $this->sdkClient->expects($this->never())->method($this->anything());

        $this->expectException(KurogamesAuthException::class);
        $this->createService()->getOauthCode($account);
    }

    /**
     * A new login made while this worker waited clears the flag and brings a fresh access token: it is used.
     */
    public function testRefreshOfAnAccountLoggedInAgainMeanwhileKeepsThatLogin(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00', 'AUTO-DEAD')->setTokenRefreshFailed(true);
        $this->databaseState = static function (KurogamesAccount $account): void {
            $account->setAutoToken('AUTO-LOGIN')->setAccessToken('ACCESS-LOGIN')->setTokenExpiresAt(new \DateTimeImmutable('2026-12-01 11:59:58'))->setTokenRefreshFailed(false);
        };
        $this->sdkClient->expects($this->never())->method($this->anything());

        $this->createService()->refresh($account);

        $this->assertSame('AUTO-LOGIN', $account->getAutoToken());
        $this->assertFalse($account->isTokenRefreshFailed());
    }

    public function testRefreshForcesARenewalOfAValidAccessToken(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-30 12:00:00');
        $this->expectRenewal();
        $this->sdkClient->expects($this->never())->method('generateOauthCode');

        $this->createService()->refresh($account);

        $this->assertSame(['refresh', 'autoLogin', 'flush', 'getToken', 'flush'], $this->trace);
        $this->assertSame('AUTO-2', $account->getAutoToken());
        $this->assertSame('ACCESS-2', $account->getAccessToken());
        $this->assertLockReleased();
    }

    public function testForcedRefreshIsSkippedWhenAnotherWorkerHasJustRenewed(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-28 12:30:00', 'AUTO-STALE');
        $this->databaseState = static function (KurogamesAccount $account): void {
            $account->setAutoToken('AUTO-ROTATED')->setAccessToken('ACCESS-ROTATED')->setTokenExpiresAt(new \DateTimeImmutable('2026-12-01 11:59:58'));
        };
        $this->sdkClient->expects($this->never())->method('autoLogin');

        $this->createService()->refresh($account);

        $this->assertSame('AUTO-ROTATED', $account->getAutoToken());
        $this->assertLockReleased();
    }

    public function testRefreshWithRefusedAutoTokenFlagsTheAccount(): void
    {
        $account = $this->createAccount('ACCESS-1', '2026-11-30 12:00:00');
        $this->sdkClient->expects($this->once())->method('autoLogin')->willThrowException(new KurogamesAuthException());

        try {
            $this->createService()->refresh($account);
            $this->fail('The refusal must be reported');
        } catch (KurogamesAuthException) {
        }

        $this->assertTrue($account->isTokenRefreshFailed());
        $this->assertLockReleased();
    }
}
