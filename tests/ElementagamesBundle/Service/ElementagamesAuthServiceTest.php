<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesCaptchaRequiredException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaLoginResult;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesAuthService;
use App\ElementagamesBundle\Service\ElementagamesProfileSyncService;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use App\GamesBundle\Model\Auth\LoginStepResult;
use App\GamesBundle\Service\AuthSessionStore;
use App\Tests\ElementagamesBundle\Fixtures\FakeElementaServer;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Email + password login with the Tencent captcha step, around a mocked SDK client (the wire format is covered by
 * ElementaSdkClientTest, and one test below runs the captcha retry through the fake server).
 */
// Collaborators are mocks shared by all tests; each test sets expectations only on what it checks
#[AllowMockObjectsWithoutExpectations]
class ElementagamesAuthServiceTest extends TestCase
{
    private const string NOW = '2026-12-18 10:00:00';
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
    private const string STORED_UDID = '11111111-2222-4333-8444-555555555555';

    private ArrayAdapter $cache;
    private AuthSessionStore $store;
    private MockClock $clock;
    private ElementaSdkClient&MockObject $sdk;
    private ElementagamesProfileSyncService&MockObject $sync;
    private ElementagamesAccountRepository&MockObject $repository;
    private EntityManagerInterface&MockObject $entityManager;

    /** @var array<string, ElementagamesAccount> accounts the repository finds by email */
    private array $accountsByEmail = [];

    /** @var array<string, ElementagamesAccount> accounts the repository finds by passport id */
    private array $accountsByPassport = [];

    /** @var array<int, ElementagamesAccount> accounts the repository finds by id */
    private array $accountsById = [];

    /** @var list<array{udid: string, captcha: ?array<string, string>}> webLogin calls of startLoginWithCaptcha() */
    private array $webLoginCalls = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->store = new AuthSessionStore('test-kernel-secret');
        $this->clock = new MockClock(self::NOW);
        $this->sdk = $this->createMock(ElementaSdkClient::class);
        $this->sync = $this->createMock(ElementagamesProfileSyncService::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        // findOneBy serves two lookups: the udid of a known email, then the account of the logged-in passport
        $this->repository = $this->createMock(ElementagamesAccountRepository::class);
        $this->repository->method('findOneBy')->willReturnCallback(function (array $criteria): ?ElementagamesAccount {
            if (array_keys($criteria) === ['user', 'email']) {
                $account = $this->accountsByEmail[$criteria['email']] ?? null;
            } elseif (array_keys($criteria) === ['user', 'accountUid']) {
                $account = $this->accountsByPassport[$criteria['accountUid']] ?? null;
            } else {
                throw new \LogicException('Unexpected criteria: ' . json_encode(array_keys($criteria)));
            }

            return $account !== null && $account->getUser() === $criteria['user'] ? $account : null;
        });
        $this->repository->method('find')->willReturnCallback(fn (mixed $id): ?ElementagamesAccount => $this->accountsById[(int) $id] ?? null);
    }

    private function createService(?ElementaSdkClient $sdk = null): ElementagamesAuthService
    {
        return new ElementagamesAuthService(
            $this->entityManager,
            $this->repository,
            $sdk ?? $this->sdk,
            $this->sync,
            $this->store,
            $this->cache,
            $this->clock,
            new NullLogger(),
        );
    }

    private static function createUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function createAccount(User $user, string $passportId = '880000000001', int $id = 7): ElementagamesAccount
    {
        $account = (new ElementagamesAccount())
            ->setUser($user)
            ->setAccountUid($passportId)
            ->setEmail('user@example.com')
            ->setChannelToken('old-channel-token')
            ->setHeiToken('old-hei-token')
            ->setUdid(self::STORED_UDID)
            ->setTokenRefreshFailed(true);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, $id);
        $this->accountsById[$id] = $account;

        return $account;
    }

    private static function login(string $passportId = '880000000001'): ElementaLoginResult
    {
        return new ElementaLoginResult('new-channel-token', 'new-hei-token', $passportId, 'sdk-uid-1', new \DateTimeImmutable('@1798675200'));
    }

    /**
     * Starts a login the server answers with a captcha, and returns its login session id and the udid it used.
     *
     * @return array{string, string}
     */
    private function startLoginWithCaptcha(ElementagamesAuthService $service, User $user, ?ElementagamesAccount $relogin = null): array
    {
        $this->sdk->method('webLogin')->willReturnCallback(function (string $email, string $password, string $udid, ?array $captcha): ElementaLoginResult {
            $this->webLoginCalls[] = ['udid' => $udid, 'captcha' => $captcha];
            if ($captcha === null) {
                throw new ElementagamesCaptchaRequiredException('tianyuIntl');
            }

            return self::login();
        });

        $result = $service->startLogin($user, 'user@example.com', 'p4ssword', $relogin);
        self::assertSame(LoginStepResult::STATUS_CAPTCHA_REQUIRED, $result->getStatus());

        return [(string) $result->getLoginSessionId(), $this->webLoginCalls[0]['udid']];
    }

    public function testNewLoginGeneratesAUdidAndCreatesTheAccount(): void
    {
        $user = self::createUser(1);
        $this->sdk->expects($this->once())->method('webLogin')
            ->with('user@example.com', 'p4ssword', $this->matchesRegularExpression(self::UUID_PATTERN), null)
            ->willReturn(self::login());
        $this->entityManager->expects($this->once())->method('persist')->with($this->isInstanceOf(ElementagamesAccount::class));
        $this->entityManager->expects($this->once())->method('flush');
        $this->sync->expects($this->once())->method('syncProfiles')->with($this->isInstanceOf(ElementagamesAccount::class));

        $result = $this->createService()->startLogin($user, '  User@Example.com ', 'p4ssword');

        self::assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        self::assertNull($result->getLoginSessionId());
        $account = $result->getAccount();
        self::assertInstanceOf(ElementagamesAccount::class, $account);
        self::assertSame($user, $account->getUser());
        self::assertSame('880000000001', $account->getAccountUid());
        self::assertSame('new-channel-token', $account->getChannelToken());
        self::assertSame('new-hei-token', $account->getHeiToken());
        self::assertMatchesRegularExpression(self::UUID_PATTERN, (string) $account->getUdid());
        self::assertSame('sdk-uid-1', $account->getSdkUid());
        self::assertSame('user@example.com', $account->getEmail(), 'Stored lowercased and trimmed');
        self::assertSame(1798675200, $account->getTokenExpiresAt()?->getTimestamp());
        self::assertFalse($account->isTokenRefreshFailed());
        self::assertEquals($this->clock->now(), $account->getLastTokenRefreshedAt());
    }

    public function testEveryNewLoginHasItsOwnUdid(): void
    {
        $udids = [];
        $this->sdk->method('webLogin')->willReturnCallback(static function (string $email, string $password, string $udid) use (&$udids): ElementaLoginResult {
            $udids[] = $udid;

            return self::login('88000000000' . count($udids));
        });
        $service = $this->createService();

        $service->startLogin(self::createUser(1), 'first@example.com', 'p4ssword');
        $service->startLogin(self::createUser(1), 'second@example.com', 'p4ssword');

        self::assertCount(2, array_unique($udids));
    }

    public function testFirstLoginOfAKnownEmailReusesTheUdidOfThatAccount(): void
    {
        $user = self::createUser(1);
        $this->accountsByEmail['user@example.com'] = $this->createAccount($user);
        $this->sdk->expects($this->once())->method('webLogin')
            ->with('user@example.com', 'p4ssword', self::STORED_UDID, null)
            ->willReturn(self::login());

        $this->createService()->startLogin($user, 'USER@example.com', 'p4ssword');
    }

    public function testTheEmailOfAnotherUserGivesNoUdid(): void
    {
        $this->accountsByEmail['user@example.com'] = $this->createAccount(self::createUser(2));
        $this->sdk->expects($this->once())->method('webLogin')
            ->with('user@example.com', 'p4ssword', $this->logicalAnd($this->matchesRegularExpression(self::UUID_PATTERN), $this->logicalNot($this->identicalTo(self::STORED_UDID))), null)
            ->willReturn(self::login('880000000009'));

        $this->createService()->startLogin(self::createUser(1), 'user@example.com', 'p4ssword');
    }

    public function testLoginOfAKnownPassportUpdatesThatAccount(): void
    {
        $user = self::createUser(1);
        $existing = $this->createAccount($user);
        $this->accountsByPassport['880000000001'] = $existing;
        $this->sdk->method('webLogin')->willReturn(self::login());
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        // Another email typed for the same passport: no udid known for it
        $result = $this->createService()->startLogin($user, 'new-address@example.com', 'p4ssword');

        self::assertSame($existing, $result->getAccount());
        self::assertSame('new-channel-token', $existing->getChannelToken());
        self::assertSame('new-hei-token', $existing->getHeiToken());
        self::assertSame('new-address@example.com', $existing->getEmail());
        self::assertFalse($existing->isTokenRefreshFailed());
    }

    public function testReloginReusesTheUdidOfTheAccountAndUpdatesIt(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $this->sdk->expects($this->once())->method('webLogin')
            ->with('user@example.com', 'p4ssword', self::STORED_UDID, null)
            ->willReturn(self::login());
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        $result = $this->createService()->startLogin($user, 'user@example.com', 'p4ssword', $account);

        self::assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        self::assertSame($account, $result->getAccount());
        self::assertSame('new-channel-token', $account->getChannelToken());
        self::assertSame(self::STORED_UDID, $account->getUdid());
        self::assertFalse($account->isTokenRefreshFailed());
        self::assertEquals($this->clock->now(), $account->getLastTokenRefreshedAt());
    }

    /**
     * A login replaces the session of its device: a re-login typed with another email must not use the account's
     * device, or a different passport (refused afterwards) would invalidate the stored session.
     */
    public function testReloginWithAnotherEmailUsesANewUdid(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $this->sdk->expects($this->once())->method('webLogin')
            ->with('other@example.com', 'p4ssword', $this->logicalNot($this->identicalTo(self::STORED_UDID)), null)
            ->willReturn(self::login());

        $this->createService()->startLogin($user, 'Other@Example.com ', 'p4ssword', $account);

        // Same passport after all (the email changed): the account keeps working with its new device
        self::assertNotSame(self::STORED_UDID, $account->getUdid());
        self::assertSame('other@example.com', $account->getEmail());
        self::assertSame('new-channel-token', $account->getChannelToken());
    }

    public function testReloginWithAnotherPassportIsRefusedAndLeavesTheAccountUntouched(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $this->sdk->method('webLogin')->willReturn(self::login('880000000999'));
        $this->entityManager->expects($this->never())->method('flush');
        $this->entityManager->expects($this->never())->method('persist');
        $this->sync->expects($this->never())->method('syncProfiles');

        try {
            $this->createService()->startLogin($user, 'other@example.com', 'p4ssword', $account);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertStringContainsString('does not match', $e->getMessage());
            self::assertSame(422, $e->getStatusCode());
        }

        self::assertSame('old-channel-token', $account->getChannelToken());
        self::assertSame('old-hei-token', $account->getHeiToken());
        self::assertSame('user@example.com', $account->getEmail());
        self::assertTrue($account->isTokenRefreshFailed());
    }

    /**
     * Logging in another stored account from a new device would end its session: refused before any call.
     */
    public function testReloginWithTheEmailOfAnotherStoredAccountIsRefusedBeforeAnyCall(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $other = $this->createAccount($user, '880000000999', 8)->setEmail('other@example.com');
        $this->accountsByEmail['other@example.com'] = $other;
        $this->sdk->expects($this->never())->method('webLogin');

        try {
            $this->createService()->startLogin($user, ' Other@Example.com', 'p4ssword', $account);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertStringContainsString('belongs to Elementa Games Account #8', $e->getMessage());
            self::assertSame(422, $e->getStatusCode());
        }

        self::assertSame('old-channel-token', $other->getChannelToken());
    }

    /**
     * The login already ended that passport's previous session: the stored account of that passport keeps the new
     * one, and the account being re-logged stays as it was.
     */
    public function testReloginLandingOnAnotherStoredPassportRenewsThatAccount(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $other = $this->createAccount($user, '880000000999', 8)->setEmail('old-address@example.com');
        $this->accountsByPassport['880000000999'] = $other;
        $this->sdk->method('webLogin')->willReturn(self::login('880000000999'));
        $this->entityManager->expects($this->never())->method('persist');

        try {
            $this->createService()->startLogin($user, 'new-address@example.com', 'p4ssword', $account);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertStringContainsString('Account #8 was logged in again instead, Account #7 is unchanged', $e->getMessage());
        }

        self::assertSame('new-channel-token', $other->getChannelToken());
        self::assertSame('new-address@example.com', $other->getEmail());
        self::assertFalse($other->isTokenRefreshFailed());
        self::assertSame('old-channel-token', $account->getChannelToken());
        self::assertTrue($account->isTokenRefreshFailed());
    }

    public function testReloginOfAnotherUsersAccountIsDeniedBeforeAnyCall(): void
    {
        $this->sdk->expects($this->never())->method('webLogin');

        $this->expectException(AccessDeniedException::class);
        $this->createService()->startLogin(self::createUser(1), 'user@example.com', 'p4ssword', $this->createAccount(self::createUser(2)));
    }

    public function testAFailingProfileSyncDoesNotFailTheLogin(): void
    {
        $this->sdk->method('webLogin')->willReturn(self::login());
        $this->sync->expects($this->once())->method('syncProfiles')->willThrowException(new ElementagamesAuthException());

        $result = $this->createService()->startLogin(self::createUser(1), 'user@example.com', 'p4ssword');

        self::assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        self::assertSame('new-channel-token', $result->getAccount()?->getChannelToken());
    }

    public function testALoginRefusalReachesTheCallerWithoutLoginSession(): void
    {
        $this->sdk->method('webLogin')->willThrowException(new ElementagamesApiException('Wrong email address or password.', 45));
        $this->entityManager->expects($this->never())->method('flush');

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('Wrong email address or password.');
        $this->createService()->startLogin(self::createUser(1), 'user@example.com', 'wrong');
    }

    public function testCaptchaRequiredOpensALoginSessionWithTheEncryptedPasswordAndTheUdid(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();

        $this->sdk->expects($this->once())->method('webLogin')->willThrowException(new ElementagamesCaptchaRequiredException('tianyuIntl'));
        $this->entityManager->expects($this->never())->method('flush');
        $result = $service->startLogin($user, 'User@Example.com', 'p4ssword');

        self::assertSame(LoginStepResult::STATUS_CAPTCHA_REQUIRED, $result->getStatus());
        self::assertSame(['provider' => 'tencent', 'app_id' => '189907502'], $result->getCaptcha());
        self::assertNull($result->getAccount());

        $session = $this->store->get($this->cache, $user, (string) $result->getLoginSessionId());
        self::assertIsArray($session);
        self::assertSame('user@example.com', $session['email']);
        self::assertNotSame('p4ssword', $session['password'], 'The password is never stored in clear');
        self::assertSame('p4ssword', $this->store->decryptSecret($session['password']));
        self::assertMatchesRegularExpression(self::UUID_PATTERN, $session['udid']);
        self::assertNull($session['reloginAccountId']);
        self::assertSame(['provider' => 'tencent', 'app_id' => '189907502'], $session['captcha']);
        self::assertSame(['provider' => 'tencent', 'app_id' => '189907502'], $service->getSessionCaptchaConfig($user, (string) $result->getLoginSessionId()));
    }

    public function testACaptchaWithoutVerifierTypeIsTheTencentOne(): void
    {
        $this->sdk->method('webLogin')->willThrowException(new ElementagamesCaptchaRequiredException(null));

        $result = $this->createService()->startLogin(self::createUser(1), 'user@example.com', 'p4ssword');

        self::assertSame(LoginStepResult::STATUS_CAPTCHA_REQUIRED, $result->getStatus());
    }

    public function testAnUnsupportedVerificationIsRefused(): void
    {
        $this->sdk->method('webLogin')->willThrowException(new ElementagamesCaptchaRequiredException('geetest'));

        $this->expectException(ElementagamesApiException::class);
        $this->expectExceptionMessage('does not support (geetest)');
        $this->createService()->startLogin(self::createUser(1), 'user@example.com', 'p4ssword');
    }

    public function testSolvedCaptchaRetriesWithTheSameUdidAndCreatesTheAccount(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        $calls = [];
        $this->sdk->expects($this->exactly(2))->method('webLogin')->willReturnCallback(static function (string $email, string $password, string $udid, ?array $captcha) use (&$calls): ElementaLoginResult {
            $calls[] = [$email, $password, $udid, $captcha];
            if ($captcha === null) {
                throw new ElementagamesCaptchaRequiredException('tianyuIntl');
            }

            return self::login();
        });
        $this->entityManager->expects($this->once())->method('persist');

        $start = $service->startLogin($user, 'user@example.com', 'p4ssword');
        $result = $service->submitCaptcha($user, (string) $start->getLoginSessionId(), ['ticket' => ' tr03-ticket ', 'randstr' => '@abC']);

        self::assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        self::assertSame(['user@example.com', 'p4ssword', $calls[0][2], ['ticket' => 'tr03-ticket', 'randstr' => '@abC']], $calls[1]);
        self::assertSame($calls[0][2], $result->getAccount()?->getUdid(), 'The account keeps the udid of the whole login');
        self::assertNull($this->store->get($this->cache, $user, (string) $start->getLoginSessionId()), 'The login session is consumed');
    }

    public function testTheCaptchaRandStrMayComeInCamelCase(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        [$loginSessionId] = $this->startLoginWithCaptcha($service, $user);

        $result = $service->submitCaptcha($user, $loginSessionId, ['ticket' => 'tr03-ticket', 'randStr' => '@xyZ']);

        self::assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        self::assertSame(['ticket' => 'tr03-ticket', 'randstr' => '@xyZ'], $this->webLoginCalls[1]['captcha']);
    }

    public function testACaptchaAskedAgainKeepsTheSameLoginSession(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        $udids = [];
        $this->sdk->expects($this->exactly(2))->method('webLogin')->willReturnCallback(static function (string $email, string $password, string $udid) use (&$udids): never {
            $udids[] = $udid;

            throw new ElementagamesCaptchaRequiredException('tianyuIntl');
        });

        $start = $service->startLogin($user, 'user@example.com', 'p4ssword');
        $retry = $service->submitCaptcha($user, (string) $start->getLoginSessionId(), ['ticket' => 'tr03-expired', 'randstr' => '@abC']);

        self::assertSame(LoginStepResult::STATUS_CAPTCHA_REQUIRED, $retry->getStatus());
        self::assertSame($start->getLoginSessionId(), $retry->getLoginSessionId());
        self::assertSame($udids[0], $udids[1]);
        $session = $this->store->get($this->cache, $user, (string) $retry->getLoginSessionId());
        self::assertIsArray($session);
        self::assertSame($udids[0], $session['udid']);
        self::assertSame('p4ssword', $this->store->decryptSecret($session['password']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFallbackTickets(): iterable
    {
        yield 'widget error ticket' => ['trerror_1001_189907502_1766052000'];
        yield 'error captcha ticket' => ['errcap_189907502'];
    }

    #[DataProvider('provideFallbackTickets')]
    public function testFallbackTicketsAreRefusedWithoutCallingElementa(string $ticket): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        $this->sdk->expects($this->once())->method('webLogin')->willThrowException(new ElementagamesCaptchaRequiredException('tianyuIntl'));
        $start = $service->startLogin($user, 'user@example.com', 'p4ssword');

        try {
            $service->submitCaptcha($user, (string) $start->getLoginSessionId(), ['ticket' => $ticket, 'randstr' => '']);
            self::fail('Expected a BadRequestHttpException.');
        } catch (BadRequestHttpException $e) {
            self::assertStringContainsString('could not load correctly', $e->getMessage());
        }

        self::assertNotNull($this->store->get($this->cache, $user, (string) $start->getLoginSessionId()), 'The user can solve the captcha again');
    }

    public function testAMissingTicketIsRefused(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        $this->sdk->expects($this->once())->method('webLogin')->willThrowException(new ElementagamesCaptchaRequiredException('tianyuIntl'));
        $start = $service->startLogin($user, 'user@example.com', 'p4ssword');

        $this->expectException(BadRequestHttpException::class);
        $service->submitCaptcha($user, (string) $start->getLoginSessionId(), ['ticket' => '  ', 'randstr' => '@abC']);
    }

    public function testAnExpiredLoginSessionIsABadRequest(): void
    {
        $this->sdk->expects($this->never())->method('webLogin');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Login session expired');
        $this->createService()->submitCaptcha(self::createUser(1), 'f47ac10b-58cc-4372-a567-0e02b2c3d479', ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);
    }

    public function testTheCaptchaConfigOfAnExpiredLoginSessionIsABadRequest(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->createService()->getSessionCaptchaConfig(self::createUser(1), 'f47ac10b-58cc-4372-a567-0e02b2c3d479');
    }

    public function testALoginSessionWithoutCaptchaHasNoCaptchaConfig(): void
    {
        $user = self::createUser(1);
        $loginSessionId = $this->store->create($this->cache, $user, ['email' => 'user@example.com', 'password' => $this->store->encryptSecret('p4ssword'), 'udid' => self::STORED_UDID]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('No captcha is pending');
        $this->createService()->getSessionCaptchaConfig($user, $loginSessionId);
    }

    public function testTheLoginSessionOfAnotherUserIsDenied(): void
    {
        $service = $this->createService();
        [$loginSessionId] = $this->startLoginWithCaptcha($service, self::createUser(1));

        $this->expectException(AccessDeniedException::class);
        $service->submitCaptcha(self::createUser(2), $loginSessionId, ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);
    }

    public function testReloginThroughTheCaptchaUpdatesTheAccount(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $service = $this->createService();
        [$loginSessionId, $udid] = $this->startLoginWithCaptcha($service, $user, $account);
        self::assertSame(self::STORED_UDID, $udid);
        self::assertSame(7, $this->store->get($this->cache, $user, $loginSessionId)['reloginAccountId'] ?? null);
        $this->entityManager->expects($this->never())->method('persist');

        $result = $service->submitCaptcha($user, $loginSessionId, ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);

        self::assertSame($account, $result->getAccount());
        self::assertSame('new-channel-token', $account->getChannelToken());
    }

    public function testReloginOfAnAccountDeletedDuringTheCaptchaIsABadRequest(): void
    {
        $user = self::createUser(1);
        $account = $this->createAccount($user);
        $service = $this->createService();
        [$loginSessionId] = $this->startLoginWithCaptcha($service, $user, $account);
        unset($this->accountsById[7]);

        try {
            $service->submitCaptcha($user, $loginSessionId, ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);
            self::fail('Expected a BadRequestHttpException.');
        } catch (BadRequestHttpException $e) {
            self::assertStringContainsString('no longer exists', $e->getMessage());
        }
        self::assertNull($this->store->get($this->cache, $user, $loginSessionId), 'The pending login and its password are gone');
    }

    public function testACaptchaRetryEndingInARefusalDeletesTheLoginSession(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        $this->sdk->method('webLogin')->willReturnCallback(static function (string $email, string $password, string $udid, ?array $captcha): never {
            throw $captcha === null ? new ElementagamesCaptchaRequiredException('tianyuIntl') : new ElementagamesApiException('Wrong email address or password.', 45);
        });
        $loginSessionId = (string) $service->startLogin($user, 'user@example.com', 'wrong')->getLoginSessionId();

        try {
            $service->submitCaptcha($user, $loginSessionId, ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertSame(45, $e->getApiCode());
        }

        self::assertNull($this->store->get($this->cache, $user, $loginSessionId), 'The pending login and its password are gone');
    }

    public function testAnOutageDuringTheCaptchaRetryKeepsTheLoginSession(): void
    {
        $user = self::createUser(1);
        $service = $this->createService();
        $this->sdk->method('webLogin')->willReturnCallback(static function (string $email, string $password, string $udid, ?array $captcha): never {
            throw $captcha === null ? new ElementagamesCaptchaRequiredException('tianyuIntl') : new ElementagamesUnavailableException();
        });
        $loginSessionId = (string) $service->startLogin($user, 'user@example.com', 'p4ssword')->getLoginSessionId();

        try {
            $service->submitCaptcha($user, $loginSessionId, ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);
            self::fail('Expected an ElementagamesUnavailableException.');
        } catch (ElementagamesUnavailableException) {
        }

        self::assertNotNull($this->store->get($this->cache, $user, $loginSessionId), 'The captcha can be sent again');
    }

    public function testTheCaptchaRetrySendsTheSameUdidAndTheSolvedCaptchaOnTheWire(): void
    {
        $server = (new FakeElementaServer())
            ->answer(1030, ['verifierType' => 'tianyuIntl'])
            ->answer(0, FakeElementaServer::sessionData());
        $user = self::createUser(1);
        $service = $this->createService($server->client());

        $start = $service->startLogin($user, 'user@example.com', 'p4ssword');
        $result = $service->submitCaptcha($user, (string) $start->getLoginSessionId(), ['ticket' => 'tr03-ticket', 'randstr' => '@abC']);

        self::assertSame(LoginStepResult::STATUS_AUTHENTICATED, $result->getStatus());
        [$first, $second] = $server->requests;
        self::assertSame($first['payload']['udid'], $second['payload']['udid']);
        self::assertSame($first['payload']['extraParams'], $second['payload']['extraParams'], 'Same email and password');
        self::assertArrayNotHasKey('captchaToken', $first['payload']);
        self::assertSame('tianyuIntl', $second['payload']['verifierType']);
        self::assertSame(['ticket' => 'tr03-ticket', 'randStr' => '@abC'], $second['payload']['captchaToken']);
        self::assertSame($first['payload']['udid'], $result->getAccount()?->getUdid());
    }
}
