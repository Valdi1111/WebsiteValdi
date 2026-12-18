<?php

namespace App\Tests\ElementagamesBundle\Service;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Model\Sdk\ElementaRole;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Service\ElementagamesProfileSyncService;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use App\ElementagamesBundle\Service\SilverPalaceService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Profiles of an account from the passport role list, with the real Silver Palace service.
 */
// Collaborators are mocks shared by all tests; each test sets expectations only on what it checks
#[AllowMockObjectsWithoutExpectations]
class ElementagamesProfileSyncServiceTest extends TestCase
{
    private const string NOW = '2026-12-18 10:00:00';

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::NOW);
    }

    private function createService(ElementaSdkClient $sdk, EntityManagerInterface $entityManager): ElementagamesProfileSyncService
    {
        $game = new SilverPalaceService(new NullLogger());

        return new ElementagamesProfileSyncService(
            $entityManager,
            $sdk,
            new ServiceLocator([SilverPalaceService::GAME_BIZ => static fn (): SilverPalaceService => $game]),
            $this->clock,
        );
    }

    private static function createAccount(): ElementagamesAccount
    {
        return (new ElementagamesAccount())
            ->setUser(new User())
            ->setAccountUid('880000000001')
            ->setChannelToken('channel-token')
            ->setHeiToken('hei-token')
            ->setUdid('udid-1');
    }

    private static function role(string $roleUid = '978000123456', string $appId = 'silver', string $serverId = '978', ?string $serverName = 'Europe', ?int $level = 34, string $name = 'Silverette'): ElementaRole
    {
        return new ElementaRole($appId, $roleUid, $name, $serverId, $serverName, $level, '10010001');
    }

    public function testSilverPalaceRolesBecomeProfilesAndOtherGamesAreIgnored(): void
    {
        $account = self::createAccount()->setTokenRefreshFailed(true);
        $sdk = $this->createMock(ElementaSdkClient::class);
        $sdk->expects($this->once())->method('queryRoles')
            ->with($this->callback(static fn (ElementaSession $session): bool => [$session->channelToken, $session->heiToken, $session->udid] === ['channel-token', 'hei-token', 'udid-1']))
            ->willReturn([self::role(), self::role('1001', appId: 'othergame', name: 'Other game role')]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('persist')->with($this->isInstanceOf(ElementagamesGameProfile::class));
        $entityManager->expects($this->once())->method('flush');

        $this->createService($sdk, $entityManager)->syncProfiles($account);

        self::assertCount(1, $account->getGameProfiles());
        $profile = $account->getGameProfiles()->first();
        self::assertInstanceOf(ElementagamesGameProfile::class, $profile);
        self::assertSame($account, $profile->getAccount());
        self::assertSame('978000123456', $profile->getGameUid());
        self::assertSame(1, $profile->getGameId());
        self::assertSame('sp', $profile->getGameBiz());
        self::assertSame('Silver Palace', $profile->getGameName());
        self::assertSame('Silverette', $profile->getNickname());
        self::assertSame(34, $profile->getLevel());
        self::assertSame('https://silverpalace.elementagames.com/favicon.ico', $profile->getIconUrl(), 'The game icon');
        self::assertSame('978', $profile->getServerId());
        self::assertSame('EU', $profile->getRegion());
        self::assertSame('EU', $profile->getParsedRegion());
        self::assertSame('Europe', $profile->getRegionName());
        self::assertSame('Etc/GMT-1', $profile->getParsedTimezone());
        self::assertSame('10010001', $profile->getAvatarId());
        self::assertTrue($profile->isActive());
        self::assertFalse($account->isTokenRefreshFailed(), 'The role list accepted the session');
        self::assertEquals($this->clock->now(), $account->getLastSyncedAt());
    }

    public function testExistingProfilesAreUpdatedByRoleUid(): void
    {
        $account = self::createAccount();
        $existing = (new ElementagamesGameProfile())->setGameUid('978000123456')->setNickname('Old name')->setLevel(20)->setActive(false);
        $account->addGameProfile($existing);

        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('queryRoles')->willReturn([self::role(level: 35, name: 'New name')]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('persist');

        $this->createService($sdk, $entityManager)->syncProfiles($account);

        self::assertCount(1, $account->getGameProfiles());
        self::assertSame('New name', $existing->getNickname());
        self::assertSame(35, $existing->getLevel());
        self::assertSame(SilverPalaceService::GAME_ICON, $existing->getIconUrl(), 'A profile synced before the icon existed gets it');
        self::assertSame('sp', $existing->getGameBiz());
        self::assertFalse($existing->isActive(), 'The user setting is kept');
    }

    public function testProfilesOfRolesNoLongerListedAreKept(): void
    {
        $account = self::createAccount();
        $account->addGameProfile((new ElementagamesGameProfile())->setGameUid('976000000001'));
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('queryRoles')->willReturn([self::role()]);

        $this->createService($sdk, $this->createStub(EntityManagerInterface::class))->syncProfiles($account);

        self::assertSame(['976000000001', '978000123456'], array_map(
            static fn (ElementagamesGameProfile $profile): ?string => $profile->getGameUid(),
            $account->getGameProfiles()->toArray(),
        ));
    }

    public function testRolesAlreadyFetchedAreNotQueriedAgain(): void
    {
        $account = self::createAccount();
        $sdk = $this->createMock(ElementaSdkClient::class);
        $sdk->expects($this->never())->method('queryRoles');

        $this->createService($sdk, $this->createStub(EntityManagerInterface::class))->syncProfiles($account, [self::role()]);

        self::assertCount(1, $account->getGameProfiles());
    }

    public function testServersAreRecognizedByIdThenByName(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('queryRoles')->willReturn([
            self::role('976000000001', serverId: '976', serverName: null),
            self::role('990000000001', serverId: '990', serverName: 'North America'),
            self::role('999000000001', serverId: '999', serverName: 'Moon'),
        ]);

        $this->createService($sdk, $this->createStub(EntityManagerInterface::class))->syncProfiles($account);

        $profiles = $account->getGameProfiles()->toArray();
        self::assertSame(['ASIA', 'Etc/GMT-8', 'ASIA'], [$profiles[0]->getRegion(), $profiles[0]->getParsedTimezone(), $profiles[0]->getRegionName()], 'Without server name, the region code is the name');
        self::assertSame(['NA', 'Etc/GMT+5', 'North America'], [$profiles[1]->getRegion(), $profiles[1]->getParsedTimezone(), $profiles[1]->getRegionName()]);
        self::assertSame([null, 'UTC', 'Moon'], [$profiles[2]->getRegion(), $profiles[2]->getParsedTimezone(), $profiles[2]->getRegionName()]);
    }

    public function testARefusedSessionFlagsTheAccountFlushesAndRethrows(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('queryRoles')->willThrowException(new ElementagamesAuthException(apiCode: 28));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('flush');
        $entityManager->expects($this->never())->method('persist');

        try {
            $this->createService($sdk, $entityManager)->syncProfiles($account);
            self::fail('Expected an ElementagamesAuthException.');
        } catch (ElementagamesAuthException $e) {
            self::assertSame(409, $e->getStatusCode());
        }

        self::assertTrue($account->isTokenRefreshFailed());
        self::assertNull($account->getLastSyncedAt());
    }

    /**
     * A re-login while the role list was asked replaced the tokens read before the call: the refusal concerns the old
     * session only, so the list is asked again with the new one and the fresh session is not flagged.
     */
    public function testARefusalAfterAReloginMeanwhileAsksAgainWithTheNewSession(): void
    {
        $account = self::createAccount();
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, 7);
        $sessions = [];
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('queryRoles')->willReturnCallback(static function (ElementaSession $session) use (&$sessions): array {
            $sessions[] = $session->channelToken;
            if ($session->channelToken === 'channel-token') {
                throw new ElementagamesAuthException(apiCode: 28);
            }

            return [self::role()];
        });
        $entityManager = $this->createMock(EntityManagerInterface::class);
        // The refresh reads the tokens the re-login stored
        $entityManager->expects($this->once())->method('refresh')->with($account)->willReturnCallback(static function (ElementagamesAccount $refreshed): void {
            $refreshed->setChannelToken('relogin-channel-token')->setHeiToken('relogin-hei-token');
        });

        $this->createService($sdk, $entityManager)->syncProfiles($account);

        self::assertSame(['channel-token', 'relogin-channel-token'], $sessions);
        self::assertFalse($account->isTokenRefreshFailed());
        self::assertCount(1, $account->getGameProfiles());
    }

    public function testAnOutageChangesNothing(): void
    {
        $account = self::createAccount();
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('queryRoles')->willThrowException(new ElementagamesUnavailableException());
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('flush');

        try {
            $this->createService($sdk, $entityManager)->syncProfiles($account);
            self::fail('Expected an ElementagamesUnavailableException.');
        } catch (ElementagamesUnavailableException) {
        }

        self::assertFalse($account->isTokenRefreshFailed());
        self::assertNull($account->getLastSyncedAt());
    }

    public function testSilverPalaceServiceIdentity(): void
    {
        $game = new SilverPalaceService(new NullLogger());

        self::assertSame('sp', $game::getGameBiz());
        self::assertSame(1, $game::getGameId());
        self::assertSame('silver', $game::getPassportAppId());
        self::assertSame('Silver Palace', $game->getGameName());
        self::assertSame('EU', $game->getRegionForServer('978', 'Asia'), 'The server id wins over the name');
        self::assertSame('EU', $game->getRegionForServer(null, '  EUROPE '));
        self::assertNull($game->getRegionForServer(null));
        self::assertSame('UTC', $game->getTimezoneForRegion(null));
    }
}
