<?php

namespace App\Tests\HoyoverseBundle\Service;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Entity\HoyoversePull;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\HoyoverseBundle\Model\Pull\ImportedPullRecord;
use App\HoyoverseBundle\Model\Pull\PullBackupImporterInterface;
use App\GamesBundle\Model\Pull\PullBackupValidationResult;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Service\Pull\LzStringDecoder;
use App\HoyoverseBundle\Repository\HoyoversePullRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use App\HoyoverseBundle\Service\Pull\Importer\StarRailStationBackupPullImporter;
use App\HoyoverseBundle\Service\Pull\Importer\StarRailStationPullRecordFactory;
use App\HoyoverseBundle\Service\Pull\NanokaCatalogService;
use App\HoyoverseBundle\Service\Pull\ManualPullService;
use App\HoyoverseBundle\Service\Pull\PullBackupImporterManager;
use App\HoyoverseBundle\Service\Pull\PullBackupImportService;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

class PullBackupImportServiceAndTrackerTest extends TestCase
{
    public function testImportServiceDeduplicatesExactAndLogicalMultisetAndHonorsDryRun(): void
    {
        $ts = new \DateTimeImmutable('2026-01-14 08:02:12', new \DateTimeZone('UTC'));
        $olderTs = new \DateTimeImmutable('2021-05-01 12:00:00', new \DateTimeZone('UTC'));

        $records = [
            // Exact pull_id already in DB -> skipped
            new ImportedPullRecord('paimon_301_20210501120000_000', '301', 'Weapon', '', 'Cool Steel', 3, $olderTs, null, true),
            // Overlapping real pull in DB (1 copy of Harbinger of Dawn exists in DB) -> first skipped, second imported
            new ImportedPullRecord('paimon_301_20260114080212_000', '301', 'Weapon', '', 'Harbinger of Dawn', 3, $ts, null, true),
            new ImportedPullRecord('paimon_301_20260114080212_001', '301', 'Weapon', '', 'Harbinger of Dawn', 3, $ts, null, true),
            // Brand new pull -> imported
            new ImportedPullRecord('paimon_301_20210501120000_001', '301', 'Character', '', 'Kamisato Ayaka', 5, $olderTs, null, true),
        ];

        $importer = new class($records) implements PullBackupImporterInterface {
            /** @param list<ImportedPullRecord> $records */
            public function __construct(private readonly array $records) {}
            public static function getKey(): string { return 'fake_gi'; }
            public function getLabel(): string { return 'Fake GI'; }
            public function getDescription(): string { return 'desc'; }
            public function getAcceptedExtensions(): array { return ['.json']; }
            public static function getSupportedGameServices(): array { return [GenshinImpactService::class]; }
            public function validate(string $filePath): PullBackupValidationResult { return PullBackupValidationResult::ok(count($this->records)); }
            public function parse(HoyoverseGameProfile $profile, string $filePath): array { return $this->records; }
        };

        $profile = $this->createProfileWithId(1, GenshinImpactService::GAME_ID);

        $persisted = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($profile);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        // Last batch, then the realign changes
        $em->expects($this->exactly(2))->method('flush');
        $em->expects($this->once())->method('clear');

        $pullRepo = $this->createStub(HoyoversePullRepository::class);
        $pullRepo->method('findExistingPullIdSet')->willReturn([
            'paimon_301_20210501120000_000' => true,
        ]);
        $pullRepo->method('findExistingLogicalPullCounts')->willReturn([
            HoyoversePullRepository::buildLogicalKey('301', $ts, 'Harbinger of Dawn') => 1,
        ]);

        $giService = new GenshinImpactService(new NullLogger());
        $locator = new ServiceLocator([
            GenshinImpactService::GAME_ID => static fn () => $giService,
        ]);

        $lockFactory = new LockFactory(new InMemoryStore());
        $manualPullService = $this->createMock(ManualPullService::class);
        $manualPullService->expects($this->once())->method('realignAll')
            ->with($profile, $giService)
            ->willReturnCallback(function () use ($lockFactory): void {
                $this->assertFalse($lockFactory->createLock(PullBackupImportService::getProfileLockKey(1))->acquire(false), 'Realign runs under the profile lock');
            });
        $service = new PullBackupImportService(
            $em,
            $pullRepo,
            new PullBackupImporterManager([$importer]),
            $lockFactory,
            $locator,
            $manualPullService,
        );

        $phases = [];
        $summary = $service->import(
            $profile,
            'fake_gi',
            '/dummy.json',
            onProgress: static function (PullImportProgress $p) use (&$phases): void {
                $phases[] = $p->phase;
            },
            dryRun: false,
        );

        $this->assertSame(4, $summary->total);
        $this->assertSame(2, $summary->imported);
        $this->assertSame(2, $summary->skipped);
        $this->assertCount(2, $persisted);
        $this->assertInstanceOf(HoyoversePull::class, $persisted[0]);
        $this->assertSame('Character Event Wish', $persisted[0]->getGachaName());
        $this->assertContains('parsing', $phases);
        $this->assertContains('importing', $phases);
    }

    public function testImportServiceDoesNotRealignOnDryRunOrWithoutImportedPulls(): void
    {
        $ts = new \DateTimeImmutable('2026-01-14 08:02:12', new \DateTimeZone('UTC'));
        $records = [new ImportedPullRecord('paimon_301_20260114080212_000', '301', 'Weapon', '', 'Cool Steel', 3, $ts, null, true)];
        $importer = new class($records) implements PullBackupImporterInterface {
            /** @param list<ImportedPullRecord> $records */
            public function __construct(private readonly array $records) {}
            public static function getKey(): string { return 'fake_gi'; }
            public function getLabel(): string { return 'Fake GI'; }
            public function getDescription(): string { return 'desc'; }
            public function getAcceptedExtensions(): array { return ['.json']; }
            public static function getSupportedGameServices(): array { return [GenshinImpactService::class]; }
            public function validate(string $filePath): PullBackupValidationResult { return PullBackupValidationResult::ok(count($this->records)); }
            public function parse(HoyoverseGameProfile $profile, string $filePath): array { return $this->records; }
        };

        $profile = $this->createProfileWithId(1, GenshinImpactService::GAME_ID);
        $giService = new GenshinImpactService(new NullLogger());
        $manualPullService = $this->createMock(ManualPullService::class);
        $manualPullService->expects($this->never())->method('realignAll');

        foreach ([[[], true], [['paimon_301_20260114080212_000' => true], false]] as [$existing, $dryRun]) {
            $em = $this->createMock(EntityManagerInterface::class);
            $em->expects($this->never())->method('flush');
            $pullRepo = $this->createStub(HoyoversePullRepository::class);
            $pullRepo->method('findExistingPullIdSet')->willReturn($existing);
            $service = new PullBackupImportService(
                $em,
                $pullRepo,
                new PullBackupImporterManager([$importer]),
                new LockFactory(new InMemoryStore()),
                new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $giService]),
                $manualPullService,
            );

            $summary = $service->import($profile, 'fake_gi', '/dummy.json', dryRun: $dryRun);
            $this->assertSame($dryRun ? 1 : 0, $summary->imported);
        }
    }

    public function testImportServiceThrowsWhenProfileLockIsHeld(): void
    {
        $importer = new class() implements PullBackupImporterInterface {
            public static function getKey(): string { return 'fake_gi'; }
            public function getLabel(): string { return 'Fake GI'; }
            public function getDescription(): string { return 'desc'; }
            public function getAcceptedExtensions(): array { return ['.json']; }
            public static function getSupportedGameServices(): array { return [GenshinImpactService::class]; }
            public function validate(string $filePath): PullBackupValidationResult { return PullBackupValidationResult::ok(1); }
            public function parse(HoyoverseGameProfile $profile, string $filePath): array { return []; }
        };

        $profile = $this->createProfileWithId(42, GenshinImpactService::GAME_ID);
        $store = new InMemoryStore();
        $lockFactory = new LockFactory($store);

        // Pre-acquire lock to simulate another concurrent pull operation
        $heldLock = $lockFactory->createLock(PullBackupImportService::getProfileLockKey(42), 60.0);
        $this->assertTrue($heldLock->acquire(false));

        $giService = new GenshinImpactService(new NullLogger());
        $service = new PullBackupImportService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(HoyoversePullRepository::class),
            new PullBackupImporterManager([$importer]),
            $lockFactory,
            new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $giService]),
            $this->createStub(ManualPullService::class),
        );

        $this->expectException(PullProfileLockedException::class);
        try {
            $service->import($profile, 'fake_gi', '/dummy.json', null, false, blockingLock: false);
        } finally {
            $heldLock->release();
        }
    }

    public function testImportServiceImportsOnlyTheChosenSourcesOfABackup(): void
    {
        // No catalog: names fall back to "Unknown ...", which is enough here
        $catalog = new NanokaCatalogService(new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 404])), new ArrayAdapter());
        $importer = new StarRailStationBackupPullImporter(
            new LzStringDecoder(),
            new StarRailStationPullRecordFactory($catalog, new HoyoverseServerTimezoneResolver()),
        );
        $fixture = __DIR__ . '/../Fixtures/StarRailStation/backup-two-profiles.dat';

        $profile = $this->createProfileWithId(3, HonkaiStarRailService::GAME_ID);
        $hsrService = new HonkaiStarRailService(new NullLogger());
        $pullRepo = $this->createStub(HoyoversePullRepository::class);
        // The collaboration pull is already stored (e.g. by the live sync)
        $pullRepo->method('findExistingPullIdSet')->willReturn(['1700000000000000501' => true]);

        $service = new PullBackupImportService(
            $this->createStub(EntityManagerInterface::class),
            $pullRepo,
            new PullBackupImporterManager([$importer]),
            new LockFactory(new InMemoryStore()),
            new ServiceLocator([HonkaiStarRailService::GAME_ID => static fn () => $hsrService]),
            $this->createStub(ManualPullService::class),
        );

        $both = $service->import($profile, 'star_rail_station_backup', $fixture, dryRun: true, sourceKeys: ['1', '2']);
        $this->assertSame([6, 5, 1], [$both->total, $both->imported, $both->skipped]);
        // Every record has an "Unresolved" warning: the one on the hand-added warp is joined to the first of them
        $this->assertStringStartsWith(
            'Skipped 1 warp(s) added by hand on Star Rail Station: they have no HoYoverse pull id. Unresolved HSR item_id "20019"',
            $both->warnings[0]
        );

        $old = $service->import($profile, 'star_rail_station_backup', $fixture, dryRun: true, sourceKeys: ['1']);
        $this->assertSame([2, 2, 0], [$old->total, $old->imported, $old->skipped]);

        // Without a choice, a backup with two profiles is refused
        try {
            $service->import($profile, 'star_rail_station_backup', $fixture, dryRun: true);
            $this->fail('Expected the import to ask for a choice of profiles');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('choose which ones to import', $e->getMessage());
        }
    }

    public function testImportServiceStoresTheCollaborationWarpsOfABackup(): void
    {
        $catalog = new NanokaCatalogService(new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 404])), new ArrayAdapter());
        $importer = new StarRailStationBackupPullImporter(
            new LzStringDecoder(),
            new StarRailStationPullRecordFactory($catalog, new HoyoverseServerTimezoneResolver()),
        );

        $profile = $this->createProfileWithId(3, HonkaiStarRailService::GAME_ID);
        $hsrService = new HonkaiStarRailService(new NullLogger());
        $pullRepo = $this->createStub(HoyoversePullRepository::class);
        $pullRepo->method('findExistingPullIdSet')->willReturn([]);

        /** @var list<HoyoversePull> $persisted */
        $persisted = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getReference')->willReturn($profile);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $manualPullService = $this->createMock(ManualPullService::class);
        $manualPullService->expects($this->once())->method('realignAll');

        $service = new PullBackupImportService(
            $em,
            $pullRepo,
            new PullBackupImporterManager([$importer]),
            new LockFactory(new InMemoryStore()),
            new ServiceLocator([HonkaiStarRailService::GAME_ID => static fn () => $hsrService]),
            $manualPullService,
        );

        $summary = $service->import($profile, 'star_rail_station_backup', __DIR__ . '/../Fixtures/StarRailStation/backup-two-profiles.dat', sourceKeys: ['1', '2']);
        $this->assertSame([6, 6, 0], [$summary->total, $summary->imported, $summary->skipped]);
        $this->assertCount(6, $persisted);

        $byType = [];
        foreach ($persisted as $pull) {
            $byType[$pull->getGachaType()][] = $pull;
        }

        $this->assertSame(['1', '11', '12', '21', '22'], array_map('strval', array_keys($byType)));
        $this->assertSame('Collaboration Character Warp', $byType['21'][0]->getGachaName());
        $this->assertSame('1700000000000000501', $byType['21'][0]->getPullId());
        $this->assertSame('2025-08-01 13:00:00', $byType['21'][0]->getPulledAt()?->format('Y-m-d H:i:s'));
        $this->assertSame('Collaboration Light Cone Warp', $byType['22'][0]->getGachaName());
        $this->assertSame('1700000000000000601', $byType['22'][0]->getPullId());
        $this->assertSame('star_rail_station_backup', $byType['22'][0]->getRawPayload()['_import_source'] ?? null);
    }

    public function testImportServiceRejectsSourcesForImportersWithoutThem(): void
    {
        $importer = new class() implements PullBackupImporterInterface {
            public static function getKey(): string { return 'fake_gi'; }
            public function getLabel(): string { return 'Fake GI'; }
            public function getDescription(): string { return 'desc'; }
            public function getAcceptedExtensions(): array { return ['.json']; }
            public static function getSupportedGameServices(): array { return [GenshinImpactService::class]; }
            public function validate(string $filePath): PullBackupValidationResult { return PullBackupValidationResult::ok(1); }
            public function parse(HoyoverseGameProfile $profile, string $filePath): array { return []; }
        };

        $giService = new GenshinImpactService(new NullLogger());
        $service = new PullBackupImportService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(HoyoversePullRepository::class),
            new PullBackupImporterManager([$importer]),
            new LockFactory(new InMemoryStore()),
            new ServiceLocator([GenshinImpactService::GAME_ID => static fn () => $giService]),
            $this->createStub(ManualPullService::class),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not let you choose what to import');
        $service->import($this->createProfileWithId(1, GenshinImpactService::GAME_ID), 'fake_gi', '/dummy.json', sourceKeys: ['1']);
    }

    public function testOperationTrackerPublishesMercureUpdatesForBackupAndSync(): void
    {
        $cache = new ArrayAdapter();
        $published = [];
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (Update $update) use (&$published): string {
            $published[] = [
                'topics' => $update->getTopics(),
                'data' => json_decode($update->getData(), true, 512, JSON_THROW_ON_ERROR),
                'private' => $update->isPrivate(),
            ];

            return 'urn:uuid:test';
        });

        $tracker = new PullOperationTracker($cache, $hub, 'hoyoverse.example.test');

        // 1. Sync operation lifecycle across 2 banners
        $syncOp = $tracker->startSyncOperation(7, 99, PullOperationKind::STOKEN_SYNC, [
            '301' => 'Character Event Wish',
            '200' => 'Standard Wish',
        ]);
        $this->assertSame('queued', $syncOp['status']);
        $this->assertNotNull($tracker->getActiveOperationForProfile(7));

        $afterPage1 = $tracker->recordSyncBannerPage($syncOp['id'], '301', 15, 5, false);
        $this->assertSame('running', $afterPage1['status']);
        $this->assertSame(15, $afterPage1['imported']);
        $this->assertSame(5, $afterPage1['promoted']);

        $afterBanner1Done = $tracker->recordSyncBannerPage($syncOp['id'], '301', 3, 0, true);
        $this->assertSame('running', $afterBanner1Done['status']);
        $this->assertSame(1, $afterBanner1Done['processed']);

        $afterAllDone = $tracker->recordSyncBannerPage($syncOp['id'], '200', 2, 0, true);
        $this->assertSame('completed', $afterAllDone['status']);
        $this->assertSame(100, $afterAllDone['percent']);
        $this->assertSame(20, $afterAllDone['imported']);
        $this->assertNull($tracker->getActiveOperationForProfile(7));

        // 2. Backup import lifecycle
        $bakOp = $tracker->startBackupImport(7, 99, 'paimon_moe', 'Paimon.moe (JSON)', 100);
        $this->assertTrue($tracker->hasActiveBackupImport(7));

        $tracker->updateBackupImportProgress($bakOp['id'], new PullImportProgress('importing', 100, 50, 40, 10));
        $current = $tracker->getOperation($bakOp['id']);
        $this->assertSame(50, $current['percent']);
        $this->assertSame(40, $current['imported']);

        // Verify Mercure broadcasts were private on the topic of the user (no profile repository here: the user who
        // started the operation stands for the owner)
        $this->assertNotEmpty($published);
        $this->assertTrue($published[0]['private']);
        $this->assertSame(['https://hoyoverse.example.test/hoyoverse/users/99/pulls/progress'], $published[0]['topics']);
        $this->assertSame('pulls:operation_progress', $published[0]['data']['action']);
    }

    private function createProfileWithId(int $id, int $gameId): HoyoverseGameProfile
    {
        $profile = (new HoyoverseGameProfile())
            ->setGameId($gameId)
            ->setRegion('os_euro')
            ->setNickname('Tester');

        $ref = new \ReflectionProperty(HoyoverseGameProfile::class, 'id');
        $ref->setValue($profile, $id);

        return $profile;
    }
}
