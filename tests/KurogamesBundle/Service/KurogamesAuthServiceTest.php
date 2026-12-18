<?php

namespace App\Tests\KurogamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Service\AuthSessionStore;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesCaptchaRequiredException;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Sdk\SdkLoginResult;
use App\KurogamesBundle\Model\Sdk\SdkToken;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Service\KurogamesAuthService;
use App\KurogamesBundle\Service\KurogamesProfileSyncService;
use App\KurogamesBundle\Service\KurogamesSessionService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

// Collaborators are mocks shared by all tests; each test sets expectations only on what it checks
#[AllowMockObjectsWithoutExpectations]
class KurogamesAuthServiceTest extends TestCase
{
    private const string EMAIL = 'rover@example.com';
    private const string PASSWORD = 'S3cret-Passw0rd!';
    private const string DEVICE = '3F2504E0-4F89-11D3-9A0C-0305E82C3301';
    private const string CUID = '502000001';
    private const array GEETEST = ['captcha_id' => 'x', 'captcha_output' => 'OUT', 'gen_time' => '1795900000', 'lot_number' => 'LOT', 'pass_token' => 'PASS'];
    private const array CAPTCHA = ['captcha_output' => 'OUT', 'gen_time' => '1795900000', 'lot_number' => 'LOT', 'pass_token' => 'PASS'];

    private ArrayAdapter $cache;
    private AuthSessionStore $store;
    private LockFactory $lockFactory;
    private KurogamesSdkClient&MockObject $sdk;
    private KurogamesProfileSyncService&MockObject $sync;
    private KurogamesAccountRepository&MockObject $repository;
    private EntityManagerInterface&MockObject $entityManager;
    private ManagerRegistry&MockObject $registry;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->logs = [];
        $this->cache = new ArrayAdapter();
        $this->store = new AuthSessionStore('test-kernel-secret');
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->sdk = $this->createMock(KurogamesSdkClient::class);
        $this->sync = $this->createMock(KurogamesProfileSyncService::class);
        $this->repository = $this->createMock(KurogamesAccountRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->registry = $this->createMock(ManagerRegistry::class);
    }

    private function createService(): KurogamesAuthService
    {
        $logs = &$this->logs;
        $logger = new class($logs) extends AbstractLogger {
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        };
        $clock = new MockClock(new \DateTimeImmutable('2026-11-28 12:00:00', new \DateTimeZone('UTC')));

        return new KurogamesAuthService(
            $this->sdk,
            new KurogamesSessionService($this->sdk, $this->entityManager, $this->lockFactory, $clock, $logger),
            $this->sync,
            $this->repository,
            $this->entityManager,
            $this->registry,
            $this->store,
            $this->cache,
            $this->lockFactory,
            $logger,
        );
    }

    private static function createUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private static function createAccount(User $user, ?string $accountUid = self::CUID, int $id = 7): KurogamesAccount
    {
        $account = (new KurogamesAccount())
            ->setUser($user)
            ->setAccountUid($accountUid)
            ->setAutoToken('OLD-AUTO')
            ->setAccessToken('OLD-ACCESS')
            ->setTokenRefreshFailed(true)
            ->setDeviceNum(self::DEVICE);
        (new \ReflectionProperty(KurogamesAccount::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private function expectTokenExchange(): void
    {
        $this->sdk->expects($this->once())->method('getToken')
            ->with('LOGIN-CODE', $this->anything())
            ->willReturn(new SdkToken('NEW-ACCESS', 259200));
    }

    private function expectNothingSaved(): void
    {
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('flush');
        $this->sync->expects($this->never())->method('syncProfiles');
    }

    /**
     * No log line may carry the email, the password or a token.
     */
    private function assertLogsHaveNoSecrets(): void
    {
        $dump = json_encode($this->logs, \JSON_THROW_ON_ERROR);
        foreach ([self::EMAIL, self::PASSWORD, 'NEW-AUTO', 'NEW-ACCESS', 'LOGIN-CODE', 'OLD-AUTO'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function testLoginCreatesTheAccountThenSyncsItsProfiles(): void
    {
        $user = self::createUser(1);
        $usedDevice = null;
        $this->sdk->expects($this->once())->method('emailLogin')
            ->willReturnCallback(function (string $email, string $password, string $deviceNum, ?array $captcha) use (&$usedDevice): SdkLoginResult {
                $this->assertSame([self::EMAIL, self::PASSWORD, null], [$email, $password, $captcha]);
                $this->assertMatchesRegularExpression('/^[0-9A-F]{8}-[0-9A-F]{4}-4[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/', $deviceNum);
                $usedDevice = $deviceNum;

                return new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO');
            });
        $this->sdk->expects($this->once())->method('getToken')
            ->willReturnCallback(function (string $code, string $deviceNum) use (&$usedDevice): SdkToken {
                $this->assertSame(['LOGIN-CODE', $usedDevice], [$code, $deviceNum]);

                return new SdkToken('NEW-ACCESS', 259200);
            });
        $this->repository->expects($this->once())->method('findOneBy')->with(['user' => $user, 'accountUid' => self::CUID])->willReturn(null);

        $order = [];
        $persisted = null;
        $this->entityManager->expects($this->once())->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted = $entity;
        });
        $this->entityManager->expects($this->once())->method('flush')->willReturnCallback(static function () use (&$order): void {
            $order[] = 'flush';
        });
        $this->sync->expects($this->once())->method('syncProfiles')->willReturnCallback(static function () use (&$order): array {
            $order[] = 'sync';

            return [];
        });

        // Surrounding whitespace of the email is dropped
        $result = $this->createService()->startLogin($user, ' '.self::EMAIL.' ', self::PASSWORD);

        $this->assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        $this->assertTrue($result->isCreated());
        $account = $result->getAccount();
        $this->assertInstanceOf(KurogamesAccount::class, $account);
        $this->assertSame($persisted, $account);
        $this->assertSame($user, $account->getUser());
        $this->assertSame(self::CUID, $account->getAccountUid());
        $this->assertSame(self::EMAIL, $account->getEmail());
        $this->assertSame($usedDevice, $account->getDeviceNum());
        $this->assertSame('NEW-AUTO', $account->getAutoToken());
        $this->assertSame('NEW-ACCESS', $account->getAccessToken());
        $this->assertSame('2026-12-01 12:00:00', $account->getTokenExpiresAt()?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $this->assertNotNull($account->getLastTokenRefreshedAt());
        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertSame(['flush', 'sync'], $order, 'The account is saved before its profiles are synced');
        $this->assertLogsHaveNoSecrets();
    }

    public function testLoginOfAnAlreadyLinkedKuroAccountUpdatesItInPlace(): void
    {
        $user = self::createUser(1);
        $existing = self::createAccount($user);
        $this->sdk->method('emailLogin')->willReturn(new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO'));
        $this->expectTokenExchange();
        $this->repository->method('findOneBy')->willReturn($existing);
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->once())->method('flush')->willReturnCallback(function (): void {
            // The tokens are written under the renewal lock of the account
            $this->assertFalse($this->lockFactory->createLock(KurogamesSessionService::getTokenLockKey(7))->acquire());
        });
        $this->sync->expects($this->once())->method('syncProfiles')->with($existing);

        $result = $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD);

        $this->assertFalse($result->isCreated());
        $this->assertSame($existing, $result->getAccount());
        $this->assertSame('NEW-AUTO', $existing->getAutoToken());
        $this->assertSame('NEW-ACCESS', $existing->getAccessToken());
        $this->assertFalse($existing->isTokenRefreshFailed());
        $this->assertNotSame(self::DEVICE, $existing->getDeviceNum(), 'The account keeps the device number that this login used');
        $this->assertTrue($this->lockFactory->createLock(KurogamesSessionService::getTokenLockKey(7))->acquire(), 'The lock is released');
    }

    public function testReloginReusesTheDeviceNumberOfTheAccount(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user);
        $this->sdk->expects($this->once())->method('emailLogin')->with(self::EMAIL, self::PASSWORD, self::DEVICE, null)
            ->willReturn(new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO'));
        $this->sdk->expects($this->once())->method('getToken')->with('LOGIN-CODE', self::DEVICE)->willReturn(new SdkToken('NEW-ACCESS', 259200));
        $this->repository->expects($this->never())->method('findOneBy');
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        $result = $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD, $account);

        $this->assertFalse($result->isCreated());
        $this->assertSame($account, $result->getAccount());
        $this->assertSame(self::DEVICE, $account->getDeviceNum());
        $this->assertSame('NEW-AUTO', $account->getAutoToken());
        $this->assertFalse($account->isTokenRefreshFailed());
    }

    private function isTokenLockHeld(int $accountId = 7): bool
    {
        $lock = $this->lockFactory->createLock(KurogamesSessionService::getTokenLockKey($accountId));
        if ($lock->acquire()) {
            $lock->release();

            return false;
        }

        return true;
    }

    /**
     * A background renewal must not run between the Kuro calls of a re-login: the lock of the account is held
     * from before emailPwd.lg to the write, and the account is read again once it is held.
     */
    public function testReloginHoldsTheRenewalLockFromTheFirstKuroCallToTheWrite(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user)->setTokenRefreshFailed(false);
        $trace = [];
        $this->entityManager->expects($this->once())->method('refresh')->with($account)->willReturnCallback(function (KurogamesAccount $account) use (&$trace): void {
            $trace[] = 'refresh:'.($this->isTokenLockHeld() ? 'locked' : 'free');
            // A renewal that ran just before was refused and flagged the account, and rotated nothing
            $account->setTokenRefreshFailed(true);
        });
        $this->sdk->expects($this->once())->method('emailLogin')->willReturnCallback(function () use (&$trace): SdkLoginResult {
            $trace[] = 'emailLogin:'.($this->isTokenLockHeld() ? 'locked' : 'free');

            return new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO');
        });
        $this->sdk->expects($this->once())->method('getToken')->willReturnCallback(function () use (&$trace): SdkToken {
            $trace[] = 'getToken:'.($this->isTokenLockHeld() ? 'locked' : 'free');

            return new SdkToken('NEW-ACCESS', 259200);
        });
        $this->entityManager->expects($this->once())->method('flush')->willReturnCallback(function () use (&$trace, $account): void {
            $trace[] = 'flush:'.($this->isTokenLockHeld() ? 'locked' : 'free');
            // The flag read under the lock is the one the login clears
            $this->assertFalse($account->isTokenRefreshFailed());
        });
        $this->sync->expects($this->once())->method('syncProfiles')->willReturnCallback(function () use (&$trace): void {
            $trace[] = 'sync:'.($this->isTokenLockHeld() ? 'locked' : 'free');
        });

        $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD, $account);

        $this->assertSame(['refresh:locked', 'emailLogin:locked', 'getToken:locked', 'flush:locked', 'sync:free'], $trace);
        $this->assertFalse($account->isTokenRefreshFailed());
        $this->assertSame('NEW-AUTO', $account->getAutoToken());
    }

    public function testFailedReloginReleasesTheRenewalLock(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user);
        $this->sdk->method('emailLogin')->willThrowException(new KurogamesUnavailableException());
        $this->expectNothingSaved();

        try {
            $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD, $account);
            $this->fail('The outage must be reported');
        } catch (KurogamesUnavailableException) {
        }

        $this->assertFalse($this->isTokenLockHeld());
    }

    /**
     * The lock is not kept while the user solves the captcha: the resumed login takes it again.
     */
    public function testCaptchaOfAReloginReleasesTheLockAndTheResumeTakesItAgain(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user);
        $locked = [];
        $attempt = 0;
        $this->sdk->method('emailLogin')->willReturnCallback(function () use (&$attempt, &$locked): SdkLoginResult {
            $locked[] = $this->isTokenLockHeld();
            if (1 === ++$attempt) {
                throw new KurogamesCaptchaRequiredException();
            }

            return new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO');
        });
        $this->expectTokenExchange();
        $this->repository->expects($this->once())->method('find')->with(7)->willReturn($account);
        $this->entityManager->expects($this->exactly(2))->method('refresh')->with($account);
        $this->entityManager->expects($this->once())->method('flush')->willReturnCallback(function (): void {
            $this->assertTrue($this->isTokenLockHeld());
        });
        $service = $this->createService();

        $sessionId = $this->startLoginAskingForCaptcha($service, $user, $account);
        $this->assertFalse($this->isTokenLockHeld(), 'No lock while the captcha is pending');

        $result = $service->submitCaptcha($user, $sessionId, self::GEETEST);

        $this->assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        $this->assertSame([true, true], $locked);
        $this->assertFalse($this->isTokenLockHeld());
    }

    /**
     * Two first logins of the same Kuro account at once: the unique index refuses the second insert, which then
     * updates the row of the first instead of failing or leaving a duplicate.
     */
    public function testConcurrentFirstLoginUpdatesTheRowOfTheOtherLogin(): void
    {
        $user = self::createUser(1);
        $other = self::createAccount($user)->setAutoToken('OTHER-AUTO')->setTokenRefreshFailed(false);
        $this->sdk->method('emailLogin')->willReturn(new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO'));
        $this->expectTokenExchange();

        $trace = [];
        // Not there at the lookup, there once the insert has been refused
        $this->repository->expects($this->exactly(2))->method('findOneBy')->willReturnCallback(function (array $criteria) use (&$trace, $user, $other): ?KurogamesAccount {
            $trace[] = 'find';
            if (1 === \count(array_keys($trace, 'find', true))) {
                $this->assertSame(['user' => $user, 'accountUid' => self::CUID], $criteria);

                return null;
            }
            // By id: the user entity is detached once the entity manager has been reset
            $this->assertSame(['user' => 1, 'accountUid' => self::CUID], $criteria);

            return $other;
        });
        $this->entityManager->expects($this->once())->method('persist');
        $this->entityManager->expects($this->exactly(2))->method('flush')->willReturnCallback(function () use (&$trace): void {
            $trace[] = 'flush';
            if (1 === \count(array_keys($trace, 'flush', true))) {
                throw new UniqueConstraintViolationException($this->createStub(DriverException::class), null);
            }
            $this->assertTrue($this->isTokenLockHeld(), 'The existing row is updated under its renewal lock');
        });
        $this->registry->expects($this->once())->method('resetManager')->willReturnCallback(function () use (&$trace): EntityManagerInterface {
            $trace[] = 'reset';

            return $this->entityManager;
        });
        $this->entityManager->expects($this->once())->method('refresh')->with($other);
        $this->sync->expects($this->once())->method('syncProfiles')->with($other);

        $result = $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD);

        $this->assertSame(['find', 'flush', 'reset', 'find', 'flush'], $trace);
        $this->assertSame($other, $result->getAccount());
        $this->assertFalse($result->isCreated());
        $this->assertSame('NEW-AUTO', $other->getAutoToken());
        $this->assertSame('NEW-ACCESS', $other->getAccessToken());
        $this->assertFalse($this->isTokenLockHeld());
        $this->assertLogsHaveNoSecrets();
    }

    public function testReloginWithAnotherKuroAccountIsRefusedAndSavesNothing(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user);
        $this->sdk->method('emailLogin')->willReturn(new SdkLoginResult('502999999', 'LOGIN-CODE', 'NEW-AUTO'));
        $this->sdk->expects($this->never())->method('getToken');
        $this->expectNothingSaved();

        try {
            $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD, $account);
            $this->fail('A re-login with another Kuro account must be refused');
        } catch (KurogamesException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
            $this->assertSame('The logged-in Kuro Games account (UID 502999999) does not match existing Account #7 (UID 502000001).', $e->getMessage());
        }

        $this->assertSame('OLD-AUTO', $account->getAutoToken());
        $this->assertSame('OLD-ACCESS', $account->getAccessToken());
        $this->assertTrue($account->isTokenRefreshFailed());
    }

    public function testReloginOfAnAccountOfAnotherUserIsDeniedBeforeCallingKuro(): void
    {
        $account = self::createAccount(self::createUser(2));
        $this->sdk->expects($this->never())->method('emailLogin');

        $this->expectException(AccessDeniedException::class);
        $this->createService()->startLogin(self::createUser(1), self::EMAIL, self::PASSWORD, $account);
    }

    /**
     * @return iterable<string, array{KurogamesException, string}>
     */
    public static function provideLoginRefusals(): iterable
    {
        yield 'unknown code' => [new KurogamesException('Kuro Games refused the request (code 10003).', 10003), 'Kuro Games refused the login (code 10003). Check the email and the password, then try again.'];
        yield 'invalid login status (409 elsewhere)' => [new KurogamesAuthException(), 'Kuro Games refused the login (code 20000). Check the email and the password, then try again.'];
        yield 'no code' => [new KurogamesException('Kuro Games did not return a login session.'), 'Kuro Games refused the login. Check the email and the password, then try again.'];
    }

    #[DataProvider('provideLoginRefusals')]
    public function testARefusedLoginIsA422WithTheCodeOnly(KurogamesException $refusal, string $expectedMessage): void
    {
        $this->sdk->method('emailLogin')->willThrowException($refusal);
        $this->sdk->expects($this->never())->method('getToken');
        $this->expectNothingSaved();

        try {
            $this->createService()->startLogin(self::createUser(1), self::EMAIL, self::PASSWORD);
            $this->fail('A refused login must throw');
        } catch (KurogamesException $e) {
            $this->assertSame(KurogamesException::class, $e::class);
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
            $this->assertSame($expectedMessage, $e->getMessage());
            $this->assertSame($refusal->getApiCode(), $e->getApiCode());
        }

        $this->assertCount(1, $this->logs);
        $this->assertSame(['code' => $refusal->getApiCode()], $this->logs[0][2]);
        $this->assertLogsHaveNoSecrets();
    }

    public function testARefusedTokenExchangeIsA422AndSavesNothing(): void
    {
        $this->sdk->method('emailLogin')->willReturn(new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO'));
        $this->sdk->method('getToken')->willThrowException(new KurogamesAuthException());
        $this->repository->method('findOneBy')->willReturn(null);
        $this->expectNothingSaved();

        try {
            $this->createService()->startLogin(self::createUser(1), self::EMAIL, self::PASSWORD);
            $this->fail('A refused token exchange must throw');
        } catch (KurogamesException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideOutageSteps(): iterable
    {
        yield 'during the login' => [true];
        yield 'during the token exchange' => [false];
    }

    #[DataProvider('provideOutageSteps')]
    public function testAnOutageIsA502AndSavesNothing(bool $duringLogin): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user);
        if ($duringLogin) {
            $this->sdk->method('emailLogin')->willThrowException(new KurogamesUnavailableException());
        } else {
            $this->sdk->method('emailLogin')->willReturn(new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO'));
            $this->sdk->method('getToken')->willThrowException(new KurogamesUnavailableException());
        }
        $this->expectNothingSaved();

        try {
            $this->createService()->startLogin($user, self::EMAIL, self::PASSWORD, $account);
            $this->fail('An outage must throw');
        } catch (KurogamesUnavailableException $e) {
            $this->assertSame(Response::HTTP_BAD_GATEWAY, $e->getStatusCode());
            $this->assertSame('Kuro Games could not be reached. Please try again later.', $e->getMessage());
        }

        $this->assertSame('OLD-AUTO', $account->getAutoToken());
        $this->assertTrue($account->isTokenRefreshFailed());
    }

    public function testAFailedProfileSyncKeepsTheSavedAccount(): void
    {
        $this->sdk->method('emailLogin')->willReturn(new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO'));
        $this->expectTokenExchange();
        $this->repository->method('findOneBy')->willReturn(null);
        $this->entityManager->expects($this->once())->method('flush');
        $this->sync->method('syncProfiles')->willThrowException(new KurogamesUnavailableException());

        $result = $this->createService()->startLogin(self::createUser(1), self::EMAIL, self::PASSWORD);

        $this->assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        $this->assertTrue($result->isCreated());
        $this->assertSame('Kuro Games profile sync after login failed.', $this->logs[0][1]);
        $this->assertSame(['account_id' => null, 'error' => KurogamesUnavailableException::class, 'code' => null], $this->logs[0][2]);
        $this->assertLogsHaveNoSecrets();
    }

    /**
     * Starts a login that Kuro answers with a captcha request, and returns the id of its login session.
     */
    private function startLoginAskingForCaptcha(KurogamesAuthService $service, User $user, ?KurogamesAccount $reloginAccount = null): string
    {
        $result = $service->startLogin($user, self::EMAIL, self::PASSWORD, $reloginAccount);

        $this->assertSame(LoginStepResult::STATUS_CAPTCHA_REQUIRED, $result->getStatus());
        $this->assertFalse($result->isCreated());
        $this->assertNull($result->getAccount());
        $this->assertSame(['version' => 4, 'use_v4' => true, 'captcha_id' => KurogamesCaptchaRequiredException::CAPTCHA_ID], $result->getCaptcha());
        $this->assertNotEmpty($result->getLoginSessionId());

        return (string) $result->getLoginSessionId();
    }

    public function testCaptchaRequestStoresTheLoginWithAnEncryptedPassword(): void
    {
        $user = self::createUser(1);
        $this->sdk->expects($this->once())->method('emailLogin')->willThrowException(new KurogamesCaptchaRequiredException());
        $this->expectNothingSaved();
        $service = $this->createService();

        $sessionId = $this->startLoginAskingForCaptcha($service, $user);

        $session = $this->store->get($this->cache, $user, $sessionId);
        $this->assertNotNull($session);
        $this->assertSame(self::EMAIL, $session['email']);
        $this->assertNull($session['reloginAccountId']);
        $this->assertMatchesRegularExpression('/^[0-9A-F-]{36}$/', $session['deviceNum']);
        $this->assertStringNotContainsString(self::PASSWORD, implode('|', array_map(strval(...), $this->cache->getValues())), 'The password is never stored in clear');
        $this->assertSame(self::PASSWORD, $this->store->decryptSecret($session['encryptedPassword']));
        $this->assertSame($session['captcha'], $service->getSessionCaptchaConfig($user, $sessionId));
        $this->assertLogsHaveNoSecrets();
    }

    public function testSolvedCaptchaResumesTheLoginWithTheSameDeviceNumber(): void
    {
        $user = self::createUser(1);
        $calls = [];
        $this->sdk->expects($this->exactly(2))->method('emailLogin')
            ->willReturnCallback(function (string $email, string $password, string $deviceNum, ?array $captcha) use (&$calls): SdkLoginResult {
                $calls[] = [$email, $password, $deviceNum, $captcha];
                if (1 === \count($calls)) {
                    throw new KurogamesCaptchaRequiredException();
                }

                return new SdkLoginResult(self::CUID, 'LOGIN-CODE', 'NEW-AUTO');
            });
        $this->sdk->expects($this->once())->method('getToken')->willReturnCallback(function (string $code, string $deviceNum) use (&$calls): SdkToken {
            $this->assertSame($calls[0][2], $deviceNum);

            return new SdkToken('NEW-ACCESS', 259200);
        });
        $this->repository->method('findOneBy')->willReturn(null);
        $this->entityManager->expects($this->once())->method('persist');
        $service = $this->createService();

        $sessionId = $this->startLoginAskingForCaptcha($service, $user);
        $result = $service->submitCaptcha($user, $sessionId, self::GEETEST);

        $this->assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        $this->assertTrue($result->isCreated());
        $this->assertSame([self::EMAIL, self::PASSWORD, $calls[0][2], self::CAPTCHA], $calls[1], 'Same login, same device number, with the 4 GeeTest fields');
        $account = $result->getAccount();
        $this->assertInstanceOf(KurogamesAccount::class, $account);
        $this->assertSame($calls[0][2], $account->getDeviceNum());
        $this->assertSame('NEW-AUTO', $account->getAutoToken());
        $this->assertNull($this->store->get($this->cache, $user, $sessionId), 'The login session is closed');
    }

    public function testCaptchaResumeOfAReloginTargetsItsAccount(): void
    {
        $user = self::createUser(1);
        $account = self::createAccount($user);
        $attempt = 0;
        $this->sdk->method('emailLogin')->willReturnCallback(function (string $email, string $password, string $deviceNum) use (&$attempt): SdkLoginResult {
            $this->assertSame(self::DEVICE, $deviceNum);
            if (1 === ++$attempt) {
                throw new KurogamesCaptchaRequiredException();
            }

            return new SdkLoginResult('502999999', 'LOGIN-CODE', 'NEW-AUTO');
        });
        $this->repository->expects($this->once())->method('find')->with(7)->willReturn($account);
        $this->expectNothingSaved();
        $service = $this->createService();

        $sessionId = $this->startLoginAskingForCaptcha($service, $user, $account);

        try {
            $service->submitCaptcha($user, $sessionId, self::GEETEST);
            $this->fail('The re-login logged in another Kuro account');
        } catch (KurogamesException $e) {
            $this->assertStringContainsString('does not match existing Account #7', $e->getMessage());
        }
        $this->assertNull($this->store->get($this->cache, $user, $sessionId), 'A refused login closes its session');
    }

    public function testCaptchaAskedAgainKeepsTheSameSession(): void
    {
        $user = self::createUser(1);
        $this->sdk->expects($this->exactly(2))->method('emailLogin')->willThrowException(new KurogamesCaptchaRequiredException());
        $this->expectNothingSaved();
        $service = $this->createService();

        $sessionId = $this->startLoginAskingForCaptcha($service, $user);
        $result = $service->submitCaptcha($user, $sessionId, self::GEETEST);

        $this->assertSame(LoginStepResult::STATUS_CAPTCHA_REQUIRED, $result->getStatus());
        $this->assertSame($sessionId, $result->getLoginSessionId());
        $session = $this->store->get($this->cache, $user, $sessionId);
        $this->assertNotNull($session);
        $this->assertSame(self::PASSWORD, $this->store->decryptSecret($session['encryptedPassword']));
    }

    public function testCaptchaResumeRefusedClosesTheSessionAndAnOutageKeepsIt(): void
    {
        $user = self::createUser(1);
        $attempt = 0;
        $this->sdk->method('emailLogin')->willReturnCallback(static function () use (&$attempt): never {
            throw match (++$attempt) {
                1 => new KurogamesCaptchaRequiredException(),
                2 => new KurogamesUnavailableException(),
                default => new KurogamesException('Kuro Games refused the request (code 10003).', 10003),
            };
        });
        $this->expectNothingSaved();
        $service = $this->createService();
        $sessionId = $this->startLoginAskingForCaptcha($service, $user);

        try {
            $service->submitCaptcha($user, $sessionId, self::GEETEST);
            $this->fail('An outage must throw');
        } catch (KurogamesUnavailableException) {
            $this->assertNotNull($this->store->get($this->cache, $user, $sessionId));
        }

        try {
            $service->submitCaptcha($user, $sessionId, self::GEETEST);
            $this->fail('A refusal must throw');
        } catch (KurogamesException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
            $this->assertNull($this->store->get($this->cache, $user, $sessionId));
        }
    }

    public function testCaptchaPayloadNeedsTheFourGeetestFields(): void
    {
        $user = self::createUser(1);
        $this->sdk->expects($this->once())->method('emailLogin')->willThrowException(new KurogamesCaptchaRequiredException());
        $service = $this->createService();
        $sessionId = $this->startLoginAskingForCaptcha($service, $user);

        try {
            $service->submitCaptcha($user, $sessionId, ['captcha_output' => 'OUT', 'gen_time' => '1', 'lot_number' => 'LOT']);
            $this->fail('A captcha payload without pass_token must be rejected');
        } catch (KurogamesException $e) {
            $this->assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
            $this->assertStringContainsString('"pass_token"', $e->getMessage());
        }
    }

    public function testCaptchaSessionIsBoundToItsUserAndExpires(): void
    {
        $user = self::createUser(1);
        $this->sdk->expects($this->once())->method('emailLogin')->willThrowException(new KurogamesCaptchaRequiredException());
        $service = $this->createService();
        $sessionId = $this->startLoginAskingForCaptcha($service, $user);

        try {
            $service->submitCaptcha(self::createUser(2), $sessionId, self::GEETEST);
            $this->fail('The session of another user must be denied');
        } catch (AccessDeniedException) {
        }

        try {
            $service->submitCaptcha($user, 'unknown-session', self::GEETEST);
            $this->fail('An unknown session must be refused');
        } catch (KurogamesException $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
            $this->assertSame('Login session expired or invalid. Please start again.', $e->getMessage());
        }
    }
}
