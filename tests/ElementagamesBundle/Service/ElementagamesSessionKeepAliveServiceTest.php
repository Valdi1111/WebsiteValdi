<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Exception\ElementagamesApiException;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaLoginResult;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\ElementagamesSessionKeepAliveService;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use App\Tests\ElementagamesBundle\Fixtures\FakeElementaServer;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Weekly fetchCurrentToken of an account: a success renews the session, a refusal flags the account unless a re-login
 * replaced the tokens during the call, an outage changes nothing.
 */
// Collaborators are mocks shared by all tests; each test sets expectations only on what it checks
#[AllowMockObjectsWithoutExpectations]
class ElementagamesSessionKeepAliveServiceTest extends TestCase
{
    private const string NOW = '2026-12-18 10:00:00';
    private const string OLD_EXPIRY = '2026-12-20 08:00:00';

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::NOW);
    }

    private function createService(ElementaSdkClient $sdk, ?EntityManagerInterface $entityManager = null): ElementagamesSessionKeepAliveService
    {
        return new ElementagamesSessionKeepAliveService($entityManager ?? $this->createStub(EntityManagerInterface::class), $sdk, $this->clock);
    }

    private static function createAccount(bool $refreshFailed = false, ?int $id = 7): ElementagamesAccount
    {
        $account = (new ElementagamesAccount())
            ->setUser(new User())
            ->setAccountUid('880000000001')
            ->setChannelToken('channel-token')
            ->setHeiToken('hei-token')
            ->setUdid('udid-1')
            ->setTokenExpiresAt(new \DateTimeImmutable(self::OLD_EXPIRY))
            ->setTokenRefreshFailed($refreshFailed);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, $id);

        return $account;
    }

    public function testASuccessStoresTheReturnedSessionAndClearsTheFlag(): void
    {
        $account = self::createAccount(refreshFailed: true);
        $sdk = $this->createMock(ElementaSdkClient::class);
        $sdk->expects($this->once())->method('fetchCurrentToken')
            ->with($this->callback(static fn (ElementaSession $session): bool => [$session->channelToken, $session->heiToken, $session->udid] === ['channel-token', 'hei-token', 'udid-1']))
            ->willReturn(new ElementaLoginResult('rotated-channel-token', 'rotated-hei-token', '', null, new \DateTimeImmutable('@1798675200')));

        self::assertTrue($this->createService($sdk)->keepAlive($account));

        self::assertSame('rotated-channel-token', $account->getChannelToken());
        self::assertSame('rotated-hei-token', $account->getHeiToken());
        self::assertSame(1798675200, $account->getTokenExpiresAt()?->getTimestamp());
        self::assertFalse($account->isTokenRefreshFailed());
        self::assertEquals($this->clock->now(), $account->getLastTokenRefreshedAt());
        self::assertSame('880000000001', $account->getAccountUid(), 'The passport id of a session read is not used');
        self::assertSame('udid-1', $account->getUdid());
    }

    public function testASuccessWithoutExpiryLeavesTheExpiryUnknown(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willReturn(new ElementaLoginResult('channel-token', 'hei-token', '', null, null));

        self::assertTrue($this->createService($sdk)->keepAlive($account));

        // The old date would soon report a working session as expired
        self::assertNull($account->getTokenExpiresAt());
        self::assertEquals($this->clock->now(), $account->getLastTokenRefreshedAt());
    }

    public function testAnAnswerWithoutTokensKeepsTheStoredSessionThroughTheWire(): void
    {
        $server = (new FakeElementaServer())->answer(0, ['expireTime' => 1_801_267_200_000]);
        $account = self::createAccount(refreshFailed: true);

        self::assertTrue($this->createService($server->client())->keepAlive($account));

        self::assertSame('channel-token', $account->getChannelToken());
        self::assertSame('hei-token', $account->getHeiToken());
        self::assertSame(1_801_267_200, $account->getTokenExpiresAt()?->getTimestamp());
        self::assertFalse($account->isTokenRefreshFailed());
        self::assertSame(['appId' => 'silver', 'channelToken' => 'channel-token', 'heiToken' => 'hei-token', 'udid' => 'udid-1'], $server->requests[0]['payload']);
    }

    public function testARefusalFlagsTheAccount(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willThrowException(new ElementagamesAuthException(apiCode: 28));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('refresh')->with($account);
        $entityManager->expects($this->never())->method('flush');

        self::assertFalse($this->createService($sdk, $entityManager)->keepAlive($account));

        self::assertTrue($account->isTokenRefreshFailed());
        self::assertSame('channel-token', $account->getChannelToken());
        self::assertNull($account->getLastTokenRefreshedAt());
        self::assertEquals(new \DateTimeImmutable(self::OLD_EXPIRY), $account->getTokenExpiresAt());
    }

    public function testARefusalAfterAReloginDuringTheCallIsNotAFailure(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willThrowException(new ElementagamesAuthException(apiCode: 28));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        // The database has the tokens of the re-login that ran meanwhile
        $entityManager->expects($this->once())->method('refresh')->with($account)
            ->willReturnCallback(static function (ElementagamesAccount $refreshed): void {
                $refreshed->setChannelToken('relogin-channel-token')->setHeiToken('relogin-hei-token');
            });

        self::assertTrue($this->createService($sdk, $entityManager)->keepAlive($account));

        self::assertFalse($account->isTokenRefreshFailed());
        self::assertSame('relogin-channel-token', $account->getChannelToken());
    }

    public function testARefusalAfterARotationOfTheHeiTokenAloneIsNotAFailure(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willThrowException(new ElementagamesAuthException());
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('refresh')->willReturnCallback(static function (ElementagamesAccount $refreshed): void {
            $refreshed->setHeiToken('relogin-hei-token');
        });

        self::assertTrue($this->createService($sdk, $entityManager)->keepAlive($account));
        self::assertFalse($account->isTokenRefreshFailed());
    }

    public function testARefusalOfAnUnsavedAccountIsAFailureWithoutRefresh(): void
    {
        $account = self::createAccount(id: null);
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willThrowException(new ElementagamesAuthException());
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('refresh');

        self::assertFalse($this->createService($sdk, $entityManager)->keepAlive($account));
        self::assertTrue($account->isTokenRefreshFailed());
    }

    public function testAnOutagePropagatesAndChangesNothing(): void
    {
        $account = self::createAccount(refreshFailed: true);
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willThrowException(new ElementagamesUnavailableException());
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('refresh');

        try {
            $this->createService($sdk, $entityManager)->keepAlive($account);
            self::fail('Expected an ElementagamesUnavailableException.');
        } catch (ElementagamesUnavailableException) {
        }

        self::assertTrue($account->isTokenRefreshFailed());
        self::assertSame('channel-token', $account->getChannelToken());
        self::assertNull($account->getLastTokenRefreshedAt());
    }

    public function testOtherApiErrorsAreLeftToTheCaller(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willThrowException(new ElementagamesApiException('Elementa Games request failed (code 1062).', 1062));

        try {
            $this->createService($sdk)->keepAlive($account);
            self::fail('Expected an ElementagamesApiException.');
        } catch (ElementagamesApiException $e) {
            self::assertSame(1062, $e->getApiCode());
        }

        self::assertFalse($account->isTokenRefreshFailed());
    }
}
