<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\GamesBundle\Exception\PullProfileLockedException;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesRecordExpiredException;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Model\Pull\ConveneMergeResult;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\KurogamesBundle\Service\Pull\ConveneRecordMerger;
use App\KurogamesBundle\Service\Pull\ConveneUrlImportService;
use App\KurogamesBundle\Service\Sdk\KurogamesSdkClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Psr\Log\NullLogger;

/**
 * One banner type of a pasted URL: a single request to the convene record API (mocked), merged under the profile lock.
 */
class ConveneUrlImportServiceTest extends TestCase
{
    private const string URL = 'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=6eb2a235b30d05efd77bedb5cf60999e&player_id=600000001&lang=en&svr_area=global&record_id=abcdef0123456789abcdef0123456789&resources_id=2201774cb7cb97d55e18c6a1e4d166ce';

    private LockFactory $lockFactory;
    /** @var list<array<string, mixed>> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    private static function profile(): KurogamesGameProfile
    {
        $profile = (new KurogamesGameProfile())->setGameUid('600000001')->setRegion('Europe');
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, 7);

        return $profile;
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function createService(array $answer, ConveneRecordMerger $merger): ConveneUrlImportService
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $this->requests[] = json_decode($options['body'], true, 16, \JSON_THROW_ON_ERROR);

            return new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR));
        });

        return new ConveneUrlImportService(new KurogamesSdkClient($client, new NullLogger(), new MockClock()), $merger, $this->lockFactory);
    }

    public function testRequestsTheTypeAndMergesItsRecordsUnderTheProfileLock(): void
    {
        $merger = $this->createMock(ConveneRecordMerger::class);
        $merger->expects($this->once())->method('merge')->willReturnCallback(function (KurogamesGameProfile $profile, int $type, array $records): ConveneMergeResult {
            $this->assertSame(3, $type);
            $this->assertSame(['2026-07-12 22:46:44|0', '2026-07-12 22:46:44|1'], array_map(static fn (ConveneRecord $r): string => $r->getIdentityKey(), $records));
            $this->assertSame([3, 3], array_map(static fn (ConveneRecord $r): int => $r->cardPoolType, $records));
            $this->assertFalse($this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey(7))->acquire(), 'The profile lock is held during the merge');

            return new ConveneMergeResult(imported: 2);
        });

        $service = $this->createService(['code' => 0, 'message' => 'success', 'data' => [
            ['cardPoolType' => 'Weapons Accurate Modulation', 'resourceId' => 1503, 'qualityLevel' => 5, 'resourceType' => 'Resonator', 'name' => 'Verina', 'count' => 1, 'time' => '2026-07-12 22:46:44'],
            ['cardPoolType' => 'Weapons Accurate Modulation', 'resourceId' => 21040023, 'qualityLevel' => 3, 'resourceType' => 'Weapon', 'name' => 'Originite: Type IV', 'count' => 1, 'time' => '2026-07-12 22:46:44'],
        ]], $merger);

        $result = $service->importType(self::profile(), ConveneUrl::fromString(self::URL), 3);

        $this->assertSame(2, $result->imported);
        $this->assertCount(1, $this->requests);
        $this->assertSame(3, $this->requests[0]['cardPoolType']);
        $this->assertSame('600000001', $this->requests[0]['playerId']);
        $this->assertTrue($this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey(7))->acquire(), 'The lock is released afterwards');
    }

    public function testAHeldLockRefusesTheImportBeforeAnyRequest(): void
    {
        $merger = $this->createMock(ConveneRecordMerger::class);
        $merger->expects($this->never())->method('merge');
        $held = $this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey(7));
        $this->assertTrue($held->acquire());

        try {
            $this->createService(['code' => 0, 'data' => []], $merger)->importType(self::profile(), ConveneUrl::fromString(self::URL), 1);
            $this->fail('The import must be refused while the profile is locked.');
        } catch (PullProfileLockedException) {
            $this->assertSame([], $this->requests);
        }
    }

    public function testAnExpiredRecordIdReleasesTheLock(): void
    {
        $merger = $this->createMock(ConveneRecordMerger::class);
        $merger->expects($this->never())->method('merge');

        try {
            $this->createService(['code' => -1, 'message' => '请求游戏获取日志异常!'], $merger)->importType(self::profile(), ConveneUrl::fromString(self::URL), 1);
            $this->fail('An expired record id must be reported.');
        } catch (KurogamesRecordExpiredException) {
            $this->assertTrue($this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey(7))->acquire());
        }
    }
}
