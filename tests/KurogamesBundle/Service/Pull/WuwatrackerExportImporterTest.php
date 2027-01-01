<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\Manual\FillerPlan;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\GamesBundle\Exception\PullImportFailedException;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Pull\ConveneRecordMerger;
use App\KurogamesBundle\Service\Pull\Importer\WuwatrackerExportImporter;
use App\KurogamesBundle\Service\Pull\ManualPullService;
use App\KurogamesBundle\Service\Pull\PullBackupImporterManager;
use App\KurogamesBundle\Service\Pull\PullBackupImportService;
use App\KurogamesBundle\Service\WutheringWavesService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * wuwatracker.com export: UTC times to the server wall clock, "group" to the position in the second, and the
 * import of the file with the merge rules of the convene history.
 */
#[AllowMockObjectsWithoutExpectations]
class WuwatrackerExportImporterTest extends TestCase
{
    private const string UID = '600000001';

    /** @var list<string> */
    private array $files = [];
    /** @var list<KurogamesPull> */
    private array $persisted = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private static function importer(): WuwatrackerExportImporter
    {
        return new WuwatrackerExportImporter(new WutheringWavesService(new NullLogger()));
    }

    private static function profile(string $region = 'Europe', string $uid = self::UID): KurogamesGameProfile
    {
        $profile = (new KurogamesGameProfile())->setGameUid($uid)->setRegion($region);
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, 7);

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private static function pull(int $type, int $resourceId, int $rarity, string $name, string $time, int $group = 1): array
    {
        return ['cardPoolType' => $type, 'resourceId' => $resourceId, 'qualityLevel' => $rarity, 'name' => $name, 'time' => $time, 'isSorted' => true, 'group' => $group];
    }

    /**
     * @param list<array<string, mixed>>|null $pulls
     * @param array<string, mixed>            $overrides
     */
    private function export(?array $pulls = null, array $overrides = []): string
    {
        $pulls ??= [
            self::pull(1, 21040043, 3, 'Gauntlets of Voyager', '2026-11-28T17:00:36+00:00'),
            // A 3-pull batch: group goes from N down to 1, the most recent record first
            self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00', 3),
            self::pull(1, 21020044, 4, 'Variation', '2026-07-12T21:46:44+00:00', 2),
            self::pull(1, 21040023, 3, 'Originite: Type IV', '2026-07-12T21:46:44+00:00', 1),
            self::pull(3, 21040013, 3, 'Gauntlets of Night', '2026-12-31T23:30:00+00:00'),
        ];
        $path = sys_get_temp_dir().'/valdi_wuwatracker_'.bin2hex(random_bytes(6)).'.json';
        file_put_contents($path, json_encode($overrides + ['siteVersion' => 'v4.8.34', 'version' => '0.0.2', 'date' => '2026-11-28T18:05:53.522Z', 'playerId' => self::UID, 'pulls' => $pulls], \JSON_THROW_ON_ERROR));

        return $this->files[] = $path;
    }

    /**
     * @param list<ConveneRecord> $records
     *
     * @return list<array{int, string, int, int}>
     */
    private static function identities(array $records): array
    {
        return array_map(static fn (ConveneRecord $r): array => [$r->cardPoolType, $r->pulledAt, $r->groupPosition, $r->resourceId], $records);
    }

    public function testMapsTheUtcTimeToTheServerWallClockAndTheGroupToThePosition(): void
    {
        $records = self::importer()->parse(self::profile(), $this->export());

        // Europe is UTC+1; position = N - group, 0 being the most recent record of the second
        $this->assertSame([
            [1, '2026-11-28 18:00:36', 0, 21040043],
            [1, '2026-07-12 22:46:44', 0, 1503],
            [1, '2026-07-12 22:46:44', 1, 21020044],
            [1, '2026-07-12 22:46:44', 2, 21040023],
            [3, '2027-01-01 00:30:00', 0, 21040013],
        ], self::identities($records));

        $this->assertSame(['weapon', 'resonator', 'weapon', 'weapon', 'weapon'], array_map(static fn (ConveneRecord $r): string => $r->resourceType, $records));
        $this->assertSame([KurogamesPull::SOURCE_WUWATRACKER], array_values(array_unique(array_map(static fn (ConveneRecord $r): string => $r->source, $records))));
        $this->assertSame(['Verina', 5], [$records[1]->name, $records[1]->rarity]);
    }

    public function testTheRegionOfTheProfileGivesTheOffset(): void
    {
        $file = $this->export([self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00')]);

        $this->assertSame('2026-07-12 16:46:44', self::importer()->parse(self::profile('America', '500000001'), $this->export([self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00')], ['playerId' => '500000001']))[0]->pulledAt);
        $this->assertSame('2026-07-13 05:46:44', self::importer()->parse(self::profile('Asia', '700000001'), $this->export([self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44Z')], ['playerId' => '700000001']))[0]->pulledAt);

        // Unknown region: the first digit of the UID tells it (6 = Europe)
        $profile = (new KurogamesGameProfile())->setGameUid(self::UID);
        $this->assertSame('2026-07-12 22:46:44', self::importer()->parse($profile, $file)[0]->pulledAt);
    }

    public function testInspectCountsTheBanners(): void
    {
        $inspection = self::importer()->inspect($this->export());

        $this->assertSame(self::UID, $inspection->gameUid);
        $this->assertSame('0.0.2', $inspection->exporterVersion);
        $this->assertSame(['1' => ['name' => 'Featured Resonator Convene', 'count' => 4], '3' => ['name' => 'Standard Resonator Convene', 'count' => 1]], $inspection->banners);
        $this->assertSame(5, $inspection->getTotalCount());
    }

    public function testRefusesTheExportOfAnotherPlayer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This export belongs to another player (UID 600000002).');

        self::importer()->parse(self::profile(), $this->export(null, ['playerId' => '600000002']));
    }

    public function testRefusesFilesThatAreNotASupportedExport(): void
    {
        $importer = self::importer();
        $cases = [
            'Unsupported wuwatracker.com export version "1.0.0".' => $this->export(null, ['version' => '1.0.0']),
            'This is not a wuwatracker.com pull history export.' => $this->export(null, ['pulls' => 'none']),
            'The export holds a pull of an unknown banner type: it cannot be imported.' => $this->export([self::pull(14, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00')]),
        ];
        $notJson = sys_get_temp_dir().'/valdi_wuwatracker_'.bin2hex(random_bytes(6)).'.json';
        file_put_contents($notJson, 'playerId,pulls');
        $cases['This is not a JSON file.'] = $this->files[] = $notJson;

        foreach ($cases as $expected => $file) {
            try {
                $importer->inspect($file);
                $this->fail('Refusal expected: '.$expected);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($expected, $e->getMessage());
            }
        }

        foreach ([
            [self::pull(1, 1503, 5, 'Verina', '2026-07-12 21:46:44')],
            // Two records of a second with the same group: the positions cannot be told
            [self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00', 2), self::pull(1, 1304, 5, 'Jinhsi', '2026-07-12T21:46:44+00:00', 2)],
            [self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00', 4)],
        ] as $pulls) {
            try {
                $importer->parse(self::profile(), $this->export($pulls));
                $this->fail('Refusal expected.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('it cannot be imported', $e->getMessage());
            }
        }
    }

    /**
     * @param array<int, array<string, array{id: int, resourceId: ?int}>> $storedByType
     */
    private function createImportService(array $storedByType, LockFactory $lockFactory): PullBackupImportService
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $repository = $this->createMock(KurogamesPullRepository::class);
        $repository->method('findIdentityMap')->willReturnCallback(static fn (KurogamesGameProfile $profile, int $type): array => $storedByType[$type] ?? []);
        $manualPullService = $this->createMock(ManualPullService::class);
        $manualPullService->method('realign')->willReturn(new FillerPlan());

        return new PullBackupImportService(
            new PullBackupImporterManager([self::importer()]),
            new ConveneRecordMerger($entityManager, $repository, $manualPullService, new WwCatalog(new ArrayAdapter())),
            $lockFactory,
            new NullLogger(),
        );
    }

    public function testImportsOnlyTheIdentitiesNotStoredYet(): void
    {
        $service = $this->createImportService([1 => ['2026-07-12 22:46:44|0' => ['id' => 1, 'resourceId' => 1503]]], new LockFactory(new InMemoryStore()));
        $phases = [];

        $summary = $service->import(self::profile(), 'wuwatracker', $this->export(), static function (PullImportProgress $progress) use (&$phases): void {
            $phases[] = $progress->phase;
        });

        $this->assertSame([5, 4, 1], [$summary->total, $summary->imported, $summary->skipped]);
        $this->assertSame('wuwatracker', $summary->importerKey);
        $this->assertSame(['completed', 4, 3, 1], [$summary->banners['1']['status'], $summary->banners['1']['processed'], $summary->banners['1']['imported'], $summary->banners['1']['skipped']]);
        $this->assertSame(['completed', 1], [$summary->banners['3']['status'], $summary->banners['3']['imported']]);
        $this->assertCount(4, $this->persisted);
        $this->assertSame(KurogamesPull::SOURCE_WUWATRACKER, $this->persisted[0]->getSource());
        $this->assertContains('importing', $phases);
    }

    public function testAConflictFailsItsBannerOnly(): void
    {
        // The stored record of that second is another item
        $service = $this->createImportService([1 => ['2026-07-12 22:46:44|0' => ['id' => 1, 'resourceId' => 1304]]], new LockFactory(new InMemoryStore()));

        $summary = $service->import(self::profile(), 'wuwatracker', $this->export());

        $this->assertSame('failed', $summary->banners['1']['status']);
        $this->assertStringContainsString('import aborted for this banner', $summary->banners['1']['error']);
        $this->assertSame('completed', $summary->banners['3']['status']);
        $this->assertSame(1, $summary->imported);
        $this->assertCount(1, $this->persisted, 'Nothing of the conflicting banner is written');
        $this->assertStringStartsWith('Featured Resonator Convene: ', $summary->warnings[0]);
    }

    public function testEveryBannerFailingFailsTheImport(): void
    {
        $service = $this->createImportService([1 => ['2026-07-12 22:46:44|0' => ['id' => 1, 'resourceId' => 1304]]], new LockFactory(new InMemoryStore()));

        $this->expectException(PullImportFailedException::class);
        $this->expectExceptionMessage('import aborted for this banner');

        $service->import(self::profile(), 'wuwatracker', $this->export([self::pull(1, 1503, 5, 'Verina', '2026-07-12T21:46:44+00:00')]));
    }

    public function testAHeldProfileLockRefusesTheImport(): void
    {
        $lockFactory = new LockFactory(new InMemoryStore());
        $held = $lockFactory->createLock(ConveneRecordMerger::getProfileLockKey(7));
        $this->assertTrue($held->acquire());

        $this->expectException(PullProfileLockedException::class);

        $this->createImportService([], $lockFactory)->import(self::profile(), 'wuwatracker', $this->export());
    }
}
