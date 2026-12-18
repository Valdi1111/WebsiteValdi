<?php

namespace App\Tests\KurogamesBundle\Service;

use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesAuthException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Model\Sdk\PlayerInfo;
use App\KurogamesBundle\Service\KurogamesProfileSyncService;
use App\KurogamesBundle\Service\KurogamesSessionService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use App\KurogamesBundle\Service\WutheringWavesService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

// Collaborators are mocks shared by all tests; each test sets expectations only on what it checks
#[AllowMockObjectsWithoutExpectations]
class KurogamesProfileSyncServiceTest extends TestCase
{
    private KurogamesSessionService&MockObject $session;
    private KurogamesSdkClient&MockObject $sdk;
    private EntityManagerInterface&MockObject $entityManager;

    protected function setUp(): void
    {
        $this->session = $this->createMock(KurogamesSessionService::class);
        $this->sdk = $this->createMock(KurogamesSdkClient::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
    }

    private function createService(): KurogamesProfileSyncService
    {
        return new KurogamesProfileSyncService(
            $this->session,
            $this->sdk,
            new WutheringWavesService(new NullLogger()),
            $this->entityManager,
            new NullLogger(),
        );
    }

    /**
     * @param list<PlayerInfo> $players
     */
    private function expectRoleList(KurogamesAccount $account, array $players): void
    {
        $this->session->expects($this->once())->method('getOauthCode')->with($account)->willReturn('OAUTH-CODE');
        $this->sdk->expects($this->once())->method('queryPlayerInfo')->with('OAUTH-CODE')->willReturn($players);
    }

    public function testCreatesOneProfilePerRegion(): void
    {
        $account = new KurogamesAccount();
        $this->expectRoleList($account, [
            new PlayerInfo('Europe', '600123456', 'Rover', 62, '1601'),
            new PlayerInfo('Asia', '700123456', null, null),
        ]);
        $persisted = [];
        $this->entityManager->expects($this->exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $this->entityManager->expects($this->once())->method('flush');

        $profiles = $this->createService()->syncProfiles($account);

        $this->assertSame($persisted, $profiles);
        $this->assertSame($profiles, $account->getGameProfiles()->toArray());

        [$europe, $asia] = $profiles;
        $this->assertSame($account, $europe->getAccount());
        $this->assertSame(3, $europe->getGameId());
        $this->assertSame('wuwa', $europe->getGameBiz());
        $this->assertSame('Wuthering Waves', $europe->getGameName());
        $this->assertSame('600123456', $europe->getGameUid());
        $this->assertSame('Rover', $europe->getNickname());
        $this->assertSame(62, $europe->getLevel());
        $this->assertSame('Europe', $europe->getRegion());
        $this->assertSame('Europe', $europe->getRegionName());
        $this->assertSame('6eb2a235b30d05efd77bedb5cf60999e', $europe->getServerId());
        $this->assertSame('Europe', $europe->getParsedRegion());
        $this->assertSame('Europe', $europe->getParsedTimezone(), 'The timezone key of a profile is its region');
        $this->assertSame('https://wutheringwaves.kurogames.com/favicon.ico', $europe->getIconUrl(), 'The game icon: headPhoto is an id, not a URL');
        $this->assertSame(WutheringWavesService::GAME_ICON, $asia->getIconUrl());

        $this->assertSame('Asia', $asia->getRegion());
        $this->assertSame('86d52186155b148b5c138ceb41be9650', $asia->getServerId());
        $this->assertNull($asia->getNickname());
        $this->assertNull($asia->getLevel());
    }

    public function testUpdatesExistingProfilesAndKeepsTheOnesNoLongerListed(): void
    {
        $account = new KurogamesAccount();
        $known = (new KurogamesGameProfile())->setGameUid('600123456')->setNickname('Old name')->setLevel(10)->setStaminaCheck(true);
        $gone = (new KurogamesGameProfile())->setGameUid('500999999')->setRegion('America')->setServerId('591d6af3a3090d8ea00d8f86cf6d7501');
        $account->addGameProfile($known)->addGameProfile($gone);
        $this->expectRoleList($account, [new PlayerInfo('Europe', '600123456', str_repeat('é', 60), 63)]);
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('remove');
        $this->entityManager->expects($this->once())->method('flush');

        $profiles = $this->createService()->syncProfiles($account);

        $this->assertSame([$known, $gone], $profiles, 'A role that the launcher no longer lists keeps its profile (and its pulls)');
        $this->assertSame(str_repeat('é', 50), $known->getNickname(), 'Nickname cut to the column length');
        $this->assertSame(63, $known->getLevel());
        $this->assertSame('Europe', $known->getRegion());
        $this->assertTrue($known->isStaminaCheck(), 'Settings are untouched');
        $this->assertSame('America', $gone->getRegion());
        $this->assertSame(WutheringWavesService::GAME_ICON, $known->getIconUrl(), 'A profile synced before the icon existed gets it');
        $this->assertNull($gone->getIconUrl(), 'A role no longer listed is not touched');
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string}>
     *                                                                                 region key, UID, expected region name, server id, parsed region, timezone key
     */
    public static function provideUnknownRegionKeys(): iterable
    {
        // Region keys other than "Europe" were never seen live
        yield 'unknown key, region from the UID' => ['EU', '600123456', 'Europe', '6eb2a235b30d05efd77bedb5cf60999e', 'Europe', 'Europe'];
        yield 'other casing, region from the UID' => ['sea', '900123456', 'SEA', '10cd7254d57e58ae560b15d51e34b4c8', 'SEA', 'SEA'];
        yield 'unknown key and unknown UID range' => ['Mars', '100123456', 'Mars', '', 'Mars', 'UTC'];
    }

    #[DataProvider('provideUnknownRegionKeys')]
    public function testUnknownRegionKeyKeepsTheProfile(string $key, string $uid, string $regionName, string $serverId, string $parsedRegion, string $timezone): void
    {
        $account = new KurogamesAccount();
        $this->expectRoleList($account, [new PlayerInfo($key, $uid, 'Rover', 20)]);
        $this->entityManager->expects($this->once())->method('persist');

        [$profile] = $this->createService()->syncProfiles($account);

        $this->assertSame($uid, $profile->getGameUid());
        $this->assertSame($key, $profile->getRegion(), 'The raw key is kept: queryRole expects it back');
        $this->assertSame($regionName, $profile->getRegionName());
        $this->assertSame($serverId, $profile->getServerId());
        $this->assertSame($parsedRegion, $profile->getParsedRegion());
        $this->assertSame($timezone, $profile->getParsedTimezone());
    }

    public function testAnEmptyRoleListKeepsTheProfiles(): void
    {
        $account = (new KurogamesAccount())->addGameProfile($profile = (new KurogamesGameProfile())->setGameUid('600123456'));
        $this->expectRoleList($account, []);

        $this->assertSame([$profile], $this->createService()->syncProfiles($account));
    }

    public function testFailuresReachTheCallerAndChangeNothing(): void
    {
        $account = new KurogamesAccount();
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('flush');

        // The session service has already flagged the account
        $this->session->method('getOauthCode')->willThrowException(new KurogamesAuthException());
        try {
            $this->createService()->syncProfiles($account);
            $this->fail('A refused session must throw');
        } catch (KurogamesAuthException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        $this->session = $this->createMock(KurogamesSessionService::class);
        $this->session->method('getOauthCode')->willReturn('OAUTH-CODE');
        $this->sdk->method('queryPlayerInfo')->willThrowException(new KurogamesUnavailableException());
        try {
            $this->createService()->syncProfiles($account);
            $this->fail('An outage must throw');
        } catch (KurogamesUnavailableException $e) {
            $this->assertSame(502, $e->getStatusCode());
        }
        $this->assertCount(0, $account->getGameProfiles());
    }
}
