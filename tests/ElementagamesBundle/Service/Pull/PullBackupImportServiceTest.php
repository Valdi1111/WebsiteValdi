<?php

namespace App\Tests\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Entity\ElementagamesPull;
use App\ElementagamesBundle\Model\Pull\ImportedPullRecord;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\ElementagamesBundle\Service\Pull\Importer\SilverPalaceHistoryExportImporter;
use App\ElementagamesBundle\Service\Pull\PullBackupImporterManager;
use App\ElementagamesBundle\Service\Pull\PullBackupImportService;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullImportSummary;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\Tests\ElementagamesBundle\Fixtures\SilverPalaceExportFixture as Fixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The merge of an export into the stored history, with the real importer and an in-memory pull table behind the
 * EntityManager and repository doubles (the suite has no database): inserts, rewrites and deletes really change the
 * table, so a second import sees what the first one wrote. The table enforces the unique identity.
 */
#[AllowMockObjectsWithoutExpectations]
class PullBackupImportServiceTest extends TestCase
{
    private const int PROFILE_ID = 3;

    private string $directory;
    private LockFactory $lockFactory;
    private MockClock $clock;
    /** @var array<int, ElementagamesPull> the pull table, by id */
    private array $table = [];
    private int $nextId = 1;
    /** @var array{persist: int, find: int, delete: int} writes of the current import */
    private array $writes = ['persist' => 0, 'find' => 0, 'delete' => 0];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/valdi_sp_import_test_' . bin2hex(random_bytes(6));
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->clock = new MockClock('2026-12-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Fixture::removeDirectory($this->directory);
    }

    private static function profile(): ElementagamesGameProfile
    {
        $profile = (new ElementagamesGameProfile())->setGameId(SilverPalaceService::GAME_ID)->setGameUid(Fixture::ROLE_ID)->setServerId(Fixture::WORLD_ID);
        (new \ReflectionProperty(ElementagamesGameProfile::class, 'id'))->setValue($profile, self::PROFILE_ID);

        return $profile;
    }

    private function createService(): PullBackupImportService
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('contains')->willReturn(true);
        $entityManager->method('persist')->willReturnCallback(function (object $pull): void {
            self::assertInstanceOf(ElementagamesPull::class, $pull);
            foreach ($this->table as $row) {
                self::assertNotSame(self::identity($row), self::identity($pull), 'Unique identity violated');
            }
            (new \ReflectionProperty(ElementagamesPull::class, 'id'))->setValue($pull, $this->nextId);
            $this->table[$this->nextId++] = $pull;
            $this->writes['persist']++;
        });
        $entityManager->method('find')->willReturnCallback(function (string $class, int $id): ?ElementagamesPull {
            $this->writes['find']++;

            return $this->table[$id] ?? null;
        });

        $repository = $this->createMock(ElementagamesPullRepository::class);
        $repository->method('findIdentityMap')->willReturnCallback(function (ElementagamesGameProfile $profile, string $poolId): array {
            $map = [];
            foreach ($this->table as $id => $pull) {
                if ($pull->getPoolId() === $poolId) {
                    $pulledAt = (string) $pull->getPulledAt()?->format('Y-m-d H:i:s');
                    $map[ImportedPullRecord::buildIdentityKey($pulledAt, (int) $pull->getGroupPosition())] = [
                        'id' => $id,
                        'fingerprint' => ImportedPullRecord::buildFingerprint((string) $pull->getItemName(), $pull->getItemType(), (int) $pull->getLevel(), $pull->getBannerName()),
                        'pulledAt' => $pulledAt,
                        'origin' => $pull->getOrigin(),
                    ];
                }
            }

            return $map;
        });
        $repository->method('deleteByIds')->willReturnCallback(function (array $ids): int {
            $deleted = 0;
            foreach ($ids as $id) {
                if (isset($this->table[$id])) {
                    unset($this->table[$id]);
                    $deleted++;
                    $this->writes['delete']++;
                }
            }

            return $deleted;
        });

        $importer = new SilverPalaceHistoryExportImporter(new SilverPalaceService(new NullLogger()));

        return new PullBackupImportService($entityManager, $repository, new PullBackupImporterManager([$importer]), $this->lockFactory, $this->clock, new NullLogger());
    }

    private static function identity(ElementagamesPull $pull): string
    {
        return $pull->getPoolId() . '|' . $pull->getPulledAt()?->format('Y-m-d H:i:s') . '|' . $pull->getGroupPosition();
    }

    /**
     * @param array<string, array<string, mixed>> $banners By pool id
     * @param list<PullImportProgress>|null       $progress
     */
    private function import(array $banners, ?array &$progress = null, array $header = []): PullImportSummary
    {
        $this->writes = ['persist' => 0, 'find' => 0, 'delete' => 0];
        $path = Fixture::write($this->directory, Fixture::export($banners, $header));
        $progress = [];

        return $this->createService()->import(self::profile(), 'silver_palace_exporter', [$path], function (PullImportProgress $update) use (&$progress): void {
            $progress[] = $update;
        });
    }

    /**
     * Stored rows of a pool, oldest first, as "date|position name".
     *
     * @return list<string>
     */
    private function stored(string $poolId): array
    {
        $rows = array_filter($this->table, static fn (ElementagamesPull $pull): bool => $pull->getPoolId() === $poolId);
        usort($rows, static fn (ElementagamesPull $a, ElementagamesPull $b): int => [$a->getPulledAt(), -$a->getGroupPosition()] <=> [$b->getPulledAt(), -$b->getGroupPosition()]);

        return array_map(static fn (ElementagamesPull $pull): string => sprintf('%s|%d %s', $pull->getPulledAt()?->format('Y-m-d H:i:s'), $pull->getGroupPosition(), $pull->getItemName()), $rows);
    }

    /**
     * Two single pulls around a 10-pull in the Standard Repertoire.
     *
     * @return list<array<string, mixed>>
     */
    private static function standardHistory(): array
    {
        return [
            Fixture::record('2026-12-10 20:00:05', 'Newest', 3),
            ...Fixture::tenPull('2026-12-10 20:00:00', 'Ten', [4 => 1]),
            Fixture::record('2026-12-09 08:00:00', 'Oldest'),
        ];
    }

    public function testTheFirstImportInsertsEveryRecordAsExported(): void
    {
        $summary = $this->import([
            '1001' => Fixture::banner(self::standardHistory()),
            // Hour skipped by DST in Europe/Rome: kept as exported
            '4001' => Fixture::banner([Fixture::record('2027-03-28 02:30:00', 'Debut star', 3, 'Debut Performance')], 'Debut Performance'),
        ], $progress);

        self::assertSame(13, $summary->total);
        self::assertSame(13, $summary->imported);
        self::assertSame(0, $summary->updated);
        self::assertSame(0, $summary->skipped);
        self::assertSame(13, $this->writes['persist']);
        self::assertSame('completed', $summary->banners['1001']['status']);
        self::assertSame(12, $summary->banners['1001']['imported']);
        self::assertSame('Debut Performance', $summary->banners['4001']['name']);
        self::assertSame(13, end($progress)->processed);

        self::assertSame('2026-12-09 08:00:00|0 Oldest', $this->stored('1001')[0]);
        self::assertSame('2026-12-10 20:00:00|9 Ten 9', $this->stored('1001')[1], 'The oldest pull of the 10-pull is its last position');
        self::assertSame('2026-12-10 20:00:05|0 Newest', $this->stored('1001')[11]);
        self::assertSame(['2027-03-28 02:30:00|0 Debut star'], $this->stored('4001'));

        $star = array_find($this->table, static fn (ElementagamesPull $pull): bool => $pull->getItemName() === 'Newest');
        self::assertSame(5, $star->getRarity());
        self::assertSame(3, $star->getLevel());
        self::assertFalse($star->isUp());
        self::assertSame(PullOrigin::Recorded, $star->getOrigin());
        self::assertSame('Standard Repertoire', $star->getBannerName());
        self::assertSame('0.2.0', $star->getExporterVersion());
        self::assertSame('2026-12-18 10:00:00', $star->getImportedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('Newest', $star->getRawPayload()['item_name'] ?? null);
    }

    public function testImportingTheSameFileAgainWritesNothing(): void
    {
        $banners = ['1001' => Fixture::banner(self::standardHistory())];
        $this->import($banners);
        $before = $this->stored('1001');
        $this->clock->modify('+1 day');

        $summary = $this->import($banners);

        self::assertSame(0, $summary->imported);
        self::assertSame(0, $summary->updated);
        self::assertSame(12, $summary->skipped);
        self::assertSame(12, $summary->banners['1001']['unchanged']);
        self::assertSame(0, $summary->banners['1001']['removed']);
        self::assertSame(['persist' => 0, 'find' => 0, 'delete' => 0], $this->writes);
        self::assertSame($before, $this->stored('1001'));
        foreach ($this->table as $pull) {
            self::assertSame('2026-12-18 10:00:00', $pull->getImportedAt()?->format('Y-m-d H:i:s'), 'Not even imported_at is rewritten');
        }
    }

    public function testALaterExportAddsTheNewPullsAndKeepsTheOlderOnes(): void
    {
        $this->import(['1001' => Fixture::banner(self::standardHistory())]);

        // Two months later: the game window dropped the single pull of December 9th
        $summary = $this->import(['1001' => Fixture::banner([
            Fixture::record('2027-02-01 12:00:00', 'February', 0),
            Fixture::record('2026-12-10 20:00:05', 'Newest', 3),
            ...Fixture::tenPull('2026-12-10 20:00:00', 'Ten', [4 => 1]),
        ])]);

        self::assertSame(1, $summary->imported);
        self::assertSame(11, $summary->skipped);
        self::assertSame(0, $summary->banners['1001']['removed']);
        self::assertCount(13, $this->stored('1001'));
        self::assertSame('2026-12-09 08:00:00|0 Oldest', $this->stored('1001')[0], 'Older than the file: kept');
        self::assertSame('2027-02-01 12:00:00|0 February', $this->stored('1001')[12]);
    }

    public function testAnOlderExportImportedLaterKeepsTheNewerPulls(): void
    {
        $this->import(['1001' => Fixture::banner([Fixture::record('2027-02-01 12:00:00', 'February'), ...self::standardHistory()])]);

        $summary = $this->import(['1001' => Fixture::banner(self::standardHistory())]);

        self::assertSame(0, $summary->banners['1001']['removed']);
        self::assertContains('2027-02-01 12:00:00|0 February', $this->stored('1001'));
        self::assertCount(13, $this->stored('1001'));
    }

    public function testTheFileRewritesARecordWhoseContentChanged(): void
    {
        $this->import(['1001' => Fixture::banner(self::standardHistory())]);
        $this->clock->modify('+1 hour');
        $history = self::standardHistory();
        // Same identity, another item (e.g. a name fixed by the game or an export in another language)
        $history[0]['item_name'] = 'Newest (renamed)';

        $summary = $this->import(['1001' => Fixture::banner($history)]);

        self::assertSame(1, $summary->updated);
        self::assertSame(11, $summary->skipped);
        self::assertSame(1, $this->writes['find']);
        self::assertSame(0, $this->writes['persist']);
        $renamed = array_find($this->table, static fn (ElementagamesPull $pull): bool => $pull->getItemName() === 'Newest (renamed)');
        self::assertNotNull($renamed);
        self::assertSame('2026-12-18 11:00:00', $renamed->getImportedAt()?->format('Y-m-d H:i:s'));
    }

    public function testStoredPullsMissingFromTheFilePeriodAreRemoved(): void
    {
        $this->import(['1001' => Fixture::banner([
            Fixture::record('2027-01-05 10:00:00', 'After the file'),
            Fixture::record('2026-12-20 10:00:00', 'Only stored'),
            Fixture::record('2026-12-10 20:00:05', 'Newest', 3),
            ...Fixture::tenPull('2026-12-10 20:00:00', 'Ten'),
            Fixture::record('2026-12-09 08:00:00', 'Oldest'),
        ])]);

        // The window cut the 10-pull: only its 4 most recent records are left, at the oldest second of the file
        $summary = $this->import(['1001' => Fixture::banner([
            Fixture::record('2026-12-25 10:00:00', 'Christmas'),
            Fixture::record('2026-12-10 20:00:05', 'Newest', 3),
            ...array_slice(Fixture::tenPull('2026-12-10 20:00:00', 'Ten'), 0, 4),
        ])]);

        self::assertSame(1, $summary->imported);
        self::assertSame(5, $summary->skipped);
        self::assertSame(1, $summary->banners['1001']['removed']);
        self::assertStringContainsString('1 stored pull(s) missing from the file between 2026-12-10 20:00:00 and 2026-12-25 10:00:00 were removed', implode(' ', $summary->warnings));
        $stored = $this->stored('1001');
        self::assertNotContains('2026-12-20 10:00:00|0 Only stored', $stored, 'Inside the period of the file: removed');
        self::assertContains('2026-12-10 20:00:00|9 Ten 9', $stored, 'The oldest second may be cut: never cleaned');
        self::assertContains('2026-12-09 08:00:00|0 Oldest', $stored, 'Older than the file: kept');
        self::assertContains('2027-01-05 10:00:00|0 After the file', $stored, 'Newer than the file: kept');
        self::assertContains('2026-12-25 10:00:00|0 Christmas', $stored);
        self::assertCount(14, $stored, '14 stored, 1 inserted, 1 removed');
    }

    public function testAnIncompleteDownloadNeverRemovesAnything(): void
    {
        $this->import(['1001' => Fixture::banner([
            Fixture::record('2026-12-20 10:00:00', 'Only stored'),
            ...self::standardHistory(),
        ])]);

        $summary = $this->import(['1001' => Fixture::banner([Fixture::record('2026-12-25 10:00:00', 'Christmas'), ...self::standardHistory()], complete: false)]);

        self::assertSame(1, $summary->imported);
        self::assertSame(0, $summary->banners['1001']['removed']);
        self::assertSame(0, $this->writes['delete']);
        self::assertContains('2026-12-20 10:00:00|0 Only stored', $this->stored('1001'));
        self::assertStringContainsString('did not finish downloading', implode(' ', $summary->warnings));
    }

    public function testUnreadableRecordsAreSkippedAndPreventRemovals(): void
    {
        $this->import(['1001' => Fixture::banner([
            Fixture::record('2026-12-20 10:00:00', 'Only stored'),
            ...self::standardHistory(),
        ])]);
        $history = [Fixture::record('2026-12-25 10:00:00', 'Christmas'), ...self::standardHistory()];
        $history[3]['level'] = 9;

        $summary = $this->import(['1001' => Fixture::banner($history)], $progress);

        self::assertSame(13, $summary->total);
        self::assertSame(1, $summary->imported);
        self::assertSame(12, $summary->skipped, '11 unchanged + 1 unreadable');
        self::assertSame(11, $summary->banners['1001']['unchanged']);
        self::assertSame(1, $summary->banners['1001']['malformed']);
        self::assertSame(13, $summary->banners['1001']['processed']);
        self::assertSame(13, end($progress)->processed, 'The progress reaches the total');
        self::assertSame(0, $summary->banners['1001']['removed']);
        self::assertContains('2026-12-20 10:00:00|0 Only stored', $this->stored('1001'));
    }

    public function testABannerThatCannotBeReadFailsAloneAndTheOthersImport(): void
    {
        $summary = $this->import([
            '1001' => Fixture::banner(self::standardHistory()),
            '4001' => Fixture::banner([
                Fixture::record('2026-11-01 10:00:00', 'Oldest', 0, 'Debut Performance'),
                Fixture::record('2026-11-02 10:00:00', 'Newest', 0, 'Debut Performance'),
            ], 'Debut Performance'),
        ], $progress);

        self::assertSame('completed', $summary->banners['1001']['status']);
        self::assertSame('failed', $summary->banners['4001']['status']);
        self::assertStringContainsString('not sorted newest first', (string) $summary->banners['4001']['error']);
        self::assertSame([], $this->stored('4001'));
        self::assertSame(14, end($progress)->processed);
    }

    public function testTheUnknownPoolAndPoolsWithoutConfigAreImported(): void
    {
        $summary = $this->import([
            'unknown' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one', 3, 'Mystery')], null),
            '2001' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Featured', 4, 'Limited Repertoire')], 'Limited Repertoire'),
        ]);

        self::assertSame(2, $summary->imported);
        self::assertSame(['2026-11-01 09:00:00|0 Odd one'], $this->stored('unknown'));
        self::assertSame(['2026-11-01 09:00:00|0 Featured'], $this->stored('2001'));
        self::assertTrue(array_find($this->table, static fn (ElementagamesPull $pull): bool => $pull->getPoolId() === '2001')?->isUp());
    }

    /**
     * "unknown" may be a different banner from one file to the next: a complete download of it is never the whole
     * history of a period, so it removes nothing.
     */
    public function testTheUnknownPoolNeverRemovesTheRowsOfAnotherFile(): void
    {
        $this->import(['unknown' => Fixture::banner([
            Fixture::record('2026-11-05 10:00:00', 'Banner X newest', 0, 'Limited Monologue'),
            Fixture::record('2026-11-03 10:00:00', 'Banner X oldest', 0, 'Limited Monologue'),
        ], null)]);

        $summary = $this->import(['unknown' => Fixture::banner([
            Fixture::record('2026-11-09 10:00:00', 'Banner Y newest', 0, 'Limited Repertoire'),
            Fixture::record('2026-11-01 10:00:00', 'Banner Y oldest', 0, 'Limited Repertoire'),
        ], null)]);

        self::assertSame(2, $summary->imported);
        self::assertSame(0, $summary->banners['unknown']['removed'] ?? 0);
        self::assertCount(4, $this->stored('unknown'), 'Banner X is still there');
    }

    /**
     * An earlier export could not tell the banner of some pulls; a later one stores them under their real pool: the
     * "unknown" copies of the very same records go, so the pulls are not counted twice.
     */
    public function testPullsOfTheUnknownPoolMoveToTheirRealPool(): void
    {
        $this->import(['unknown' => Fixture::banner([
            Fixture::record('2026-11-02 10:00:00', 'Featured', 4, 'Limited Repertoire'),
            // Another banner's pull at the very second of a record below: same slot, other content, so it stays
            Fixture::record('2026-11-01 10:00:00', 'Not this one', 0, 'Limited Monologue'),
        ], null)]);

        $summary = $this->import(['2001' => Fixture::banner([
            Fixture::record('2026-11-02 10:00:00', 'Featured', 4, 'Limited Repertoire'),
            Fixture::record('2026-11-01 10:00:00', 'Plain', 0, 'Limited Repertoire'),
        ], 'Limited Repertoire')]);

        self::assertSame(2, $summary->imported);
        self::assertSame(['2026-11-01 10:00:00|0 Plain', '2026-11-02 10:00:00|0 Featured'], $this->stored('2001'));
        self::assertSame(['2026-11-01 10:00:00|0 Not this one'], $this->stored('unknown'));
        self::assertStringContainsString("1 pull(s) stored earlier under the unknown banner are this banner's", implode(' ', $summary->warnings));
    }

    public function testAFileOfAnotherRoleImportsNothing(): void
    {
        try {
            $this->import(['1001' => Fixture::banner(self::standardHistory())], header: ['role_id' => '978999999999']);
            self::fail('The import must fail.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('This export belongs to another role', $e->getMessage());
        }

        self::assertSame([], $this->table);
    }

    public function testTheProfileLockIsTakenWithoutWaiting(): void
    {
        $lock = $this->lockFactory->createLock(PullBackupImportService::getProfileLockKey(self::PROFILE_ID));
        $lock->acquire();

        $this->expectException(PullProfileLockedException::class);
        $this->import(['1001' => Fixture::banner(self::standardHistory())]);
    }

    public function testTheBannerProgressIsKeyedByPoolId(): void
    {
        $path = Fixture::write($this->directory, Fixture::export([
            '1001' => Fixture::banner(self::standardHistory()),
            'unknown' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one')], null),
        ]));
        $importer = new SilverPalaceHistoryExportImporter(new SilverPalaceService(new NullLogger()));

        $banners = $this->createService()->buildBannerProgress($importer, [$path]);

        self::assertSame(['1001', 'unknown'], array_map('strval', array_keys($banners)));
        self::assertSame(['gacha_type' => '1001', 'name' => 'Standard Repertoire', 'status' => 'queued', 'total' => 12], array_intersect_key($banners['1001'], array_flip(['gacha_type', 'name', 'status', 'total'])));
    }
}
