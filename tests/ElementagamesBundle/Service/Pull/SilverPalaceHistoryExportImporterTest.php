<?php

namespace App\Tests\ElementagamesBundle\Service\Pull;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Pull\ImportedPullBanner;
use App\ElementagamesBundle\Model\Pull\ImportedPullRecord;
use App\ElementagamesBundle\Service\Pull\Importer\SilverPalaceHistoryExportImporter;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\Tests\ElementagamesBundle\Fixtures\SilverPalaceExportFixture as Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * silver-palace-exporter files: format detection, role and server checks, positions inside a second, order and
 * unreadable records. The fixtures follow the exporter's description (no real file yet).
 */
class SilverPalaceHistoryExportImporterTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/valdi_sp_importer_test_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        Fixture::removeDirectory($this->directory);
    }

    private static function importer(): SilverPalaceHistoryExportImporter
    {
        return new SilverPalaceHistoryExportImporter(new SilverPalaceService(new NullLogger()));
    }

    private static function profile(?string $serverId = Fixture::WORLD_ID): ElementagamesGameProfile
    {
        $profile = (new ElementagamesGameProfile())->setGameId(SilverPalaceService::GAME_ID)->setGameUid(Fixture::ROLE_ID);

        return $profile->setServerId($serverId);
    }

    /**
     * @param array<string, mixed>|string $export
     * @return list<ImportedPullBanner>
     */
    private function parse(array|string $export, ?ElementagamesGameProfile $profile = null): array
    {
        return self::importer()->parse($profile ?? self::profile(), Fixture::write($this->directory, $export));
    }

    /**
     * @param list<ImportedPullBanner> $banners
     */
    private static function banner(array $banners, string $poolId): ImportedPullBanner
    {
        foreach ($banners as $banner) {
            if ($banner->poolId === $poolId) {
                return $banner;
            }
        }

        self::fail(sprintf('Banner %s not found.', $poolId));
    }

    public function testInspectReadsTheHeaderAndEveryBanner(): void
    {
        $path = Fixture::write($this->directory, Fixture::export([
            '1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')]),
            '4001' => Fixture::banner(Fixture::tenPull('2026-11-02 18:30:00', 'Debut', [], 'Debut Performance'), 'Debut Performance', complete: false),
            'unknown' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one', 0, 'Moonlit Encore')], null),
        ]));

        $inspection = self::importer()->inspect($path);

        self::assertSame(Fixture::ROLE_ID, $inspection->gameUid);
        self::assertSame(Fixture::WORLD_ID, $inspection->worldId);
        self::assertSame('0.2.0', $inspection->exporterVersion);
        self::assertSame(12, $inspection->getTotalCount());
        self::assertSame(['pool_id' => '1001', 'name' => 'Standard Repertoire', 'count' => 1, 'complete' => true], $inspection->banners['1001']);
        self::assertSame(['pool_id' => '4001', 'name' => 'Debut Performance', 'count' => 10, 'complete' => false], $inspection->banners['4001']);
        // No banner name: the pool_type_name of its first record, marked as the unknown pool
        self::assertSame('Unknown banner (Moonlit Encore)', $inspection->banners['unknown']['name']);
    }

    public function testEitherIdentifyingKeyIsEnough(): void
    {
        $banners = ['1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])];

        $withoutGame = Fixture::export($banners);
        unset($withoutGame['game']);
        $withoutExporter = Fixture::export($banners);
        unset($withoutExporter['exporter']);

        self::assertCount(1, $this->parse($withoutGame));
        self::assertCount(1, $this->parse($withoutExporter));
    }

    public function testFilesOfThePowershellScriptOfTheSiteAreRead(): void
    {
        // As export_silver_palace_pulls.ps1 writes it (its own JSON writer: two-space indent, banner name taken from
        // the pool_type_name of the newest record, region from the gacha host)
        $file = <<<'JSON'
            {
              "game": "silver_palace",
              "exporter": "websitevaldi-powershell",
              "exporter_version": "1.0.0",
              "format_version": 2,
              "updated_at": "2026-12-18T20:15:03+00:00",
              "region": "eu",
              "world_id": "978",
              "role_id": "978000123456",
              "lang": "c_en",
              "banners": {
                "1001": {
                  "name": "Standard Repertoire",
                  "updated_at": "2026-12-18T20:15:03+00:00",
                  "last_download_complete": true,
                  "count": 2,
                  "records": [
                    {
                      "item_type_name": "Character",
                      "item_name": "Sylvie",
                      "level": 3,
                      "pool_type_name": "Standard Repertoire",
                      "date": "2026-12-10 20:00:00"
                    },
                    {
                      "item_type_name": "Motive",
                      "item_name": "Encore",
                      "level": 1,
                      "pool_type_name": "Standard Repertoire",
                      "date": "2026-12-10 20:00:00"
                    }
                  ]
                },
                "4001": {
                  "name": null,
                  "updated_at": "2026-12-18T20:15:03+00:00",
                  "last_download_complete": true,
                  "count": 0,
                  "records": []
                }
              }
            }

            JSON;

        $inspection = self::importer()->inspect(Fixture::write($this->directory, $file));
        self::assertSame('ps-1.0.0', $inspection->exporterVersion, 'Rows written by the script can be told apart');
        self::assertSame(Fixture::ROLE_ID, $inspection->gameUid);

        $banners = $this->parse($file);
        $standard = self::banner($banners, '1001');
        self::assertTrue($standard->isAuthoritative());
        self::assertSame(['Sylvie', 'Encore'], array_map(static fn (ImportedPullRecord $record): string => $record->itemName, $standard->records));
        self::assertSame('ps-1.0.0', $standard->records[0]->exporterVersion);
        $debut = self::banner($banners, '4001');
        self::assertSame([], $debut->records, 'A banner without pulls is a complete, empty download');
        self::assertNull($debut->error);
    }

    public function testThePowershellExporterNameAloneIdentifiesTheFile(): void
    {
        $export = Fixture::export(
            ['1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])],
            ['exporter' => SilverPalaceHistoryExportImporter::POWERSHELL_EXPORTER, 'exporter_version' => '1.0.0'],
        );
        unset($export['game']);

        self::assertSame('ps-1.0.0', self::banner($this->parse($export), '1001')->records[0]->exporterVersion);
        // The version of silver-palace-exporter files is kept as it is
        self::assertSame('0.2.0', self::importer()->inspect(Fixture::write($this->directory, Fixture::export(['1001' => Fixture::banner([])])))->exporterVersion);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string}>
     */
    public static function refusedFiles(): iterable
    {
        $banners = ['1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])];

        yield 'not JSON' => ['{"game": "silver_palace", ', 'Invalid JSON'];
        yield 'another exporter' => [['format' => 'nte-history-export', 'format_version' => 1, 'records' => []], 'This is not a silver-palace-exporter file'];
        yield 'another game' => [Fixture::export($banners, ['game' => 'neverness_to_everness']), 'This export is not a Silver Palace history'];
        yield 'format version 1' => [Fixture::export($banners, ['format_version' => 1]), 'Unsupported silver-palace-exporter format version "1": only version 2 is supported.'];
        yield 'format version 3' => [Fixture::export($banners, ['format_version' => 3]), 'format version "3"'];
        yield 'no format version' => [Fixture::export($banners, ['format_version' => null]), 'has no format version: only version 2 is supported.'];
        yield 'no banners' => [Fixture::export([]), 'No banners found'];
        yield 'banners as a list' => [Fixture::export([Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])]), '"banners" must be keyed by pool id'];
    }

    /**
     * @param array<string, mixed>|string $export
     */
    #[DataProvider('refusedFiles')]
    public function testRefusesFilesItCannotRead(array|string $export, string $message): void
    {
        $path = Fixture::write($this->directory, $export);

        try {
            self::importer()->inspect($path);
            self::fail('The file must be refused.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testRefusesTheFileOfAnotherRole(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This export belongs to another role (role id 978999999999, this profile is 978000123456).');

        $this->parse(Fixture::export(['1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])], ['role_id' => '978999999999']));
    }

    public function testRefusesTheFileOfAnotherServer(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This export belongs to another server (world id 976, this profile is on 978).');

        $this->parse(Fixture::export(['1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])], ['world_id' => '976']));
    }

    public function testMissingRoleOrServerValuesAreNotCompared(): void
    {
        $banners = ['1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')])];

        self::assertCount(1, $this->parse(Fixture::export($banners, ['role_id' => null, 'world_id' => null])));
        // A profile without server id accepts any world
        self::assertCount(1, $this->parse(Fixture::export($banners, ['world_id' => '976']), self::profile(null)));
        // Numbers are read as strings
        self::assertCount(1, $this->parse(Fixture::export($banners, ['role_id' => 978000123456, 'world_id' => 978])));
    }

    public function testATenPullGetsPositionsFromTheNewestRecord(): void
    {
        $records = [
            Fixture::record('2026-12-10 20:00:05', 'Single after'),
            ...Fixture::tenPull('2026-12-10 20:00:00', 'Ten', [3 => 1, 7 => 3]),
            Fixture::record('2026-12-09 08:00:00', 'Single before'),
        ];

        $banner = self::banner($this->parse(Fixture::export(['1001' => Fixture::banner($records)])), '1001');

        self::assertTrue($banner->complete);
        self::assertTrue($banner->isAuthoritative());
        self::assertCount(12, $banner->records);
        self::assertSame(
            ['2026-12-10 20:00:05|0', '2026-12-10 20:00:00|0', '2026-12-10 20:00:00|1', '2026-12-10 20:00:00|2', '2026-12-10 20:00:00|3', '2026-12-10 20:00:00|4', '2026-12-10 20:00:00|5', '2026-12-10 20:00:00|6', '2026-12-10 20:00:00|7', '2026-12-10 20:00:00|8', '2026-12-10 20:00:00|9', '2026-12-09 08:00:00|0'],
            array_map(static fn (ImportedPullRecord $record): string => $record->getIdentityKey(), $banner->records),
        );
        // Position 0 is the first record listed in the second, i.e. the most recent one
        self::assertSame('Ten 0', $banner->records[1]->itemName);
        self::assertSame('Ten 9', $banner->records[10]->itemName);
        self::assertSame(5, $banner->records[8]->rarity, 'Level 3 at index 7 of the 10-pull');
        self::assertSame(7, $banner->records[8]->groupPosition);
    }

    public function testRecordsAreMappedWithTheirLevelsAndKeepTheirRawRow(): void
    {
        $records = [
            Fixture::record('2026-12-10 20:00:04', 'Rate-up star', 4, 'Limited Repertoire', extra: ['gacha_id' => 77, 'note' => 'kept']),
            Fixture::record('2026-12-10 20:00:03', 'Standard star', 3, 'Limited Repertoire'),
            Fixture::record('2026-12-10 20:00:02', 'Rate-up purple', 2, 'Limited Repertoire', 'Motive'),
            Fixture::record('2026-12-10 20:00:01', 'Purple', '1', 'Limited Repertoire'),
            Fixture::record('2026-12-10 20:00:00', 'Blue', 0, 'Limited Repertoire'),
        ];

        $banner = self::banner($this->parse(Fixture::export(['2001' => Fixture::banner($records, 'Limited Repertoire')], ['exporter_version' => '0.2.1'])), '2001');

        self::assertSame('2001', $banner->poolId);
        self::assertSame('Limited-Time Repertoire', $banner->name, 'A known pool takes the game\'s name');
        self::assertSame([5, 5, 4, 4, 3], array_map(static fn (ImportedPullRecord $record): int => $record->rarity, $banner->records));
        self::assertSame([4, 3, 2, 1, 0], array_map(static fn (ImportedPullRecord $record): int => $record->level, $banner->records));
        self::assertSame([true, false, true, false, null], array_map(static fn (ImportedPullRecord $record): ?bool => $record->isUp, $banner->records));
        self::assertSame('Motive', $banner->records[2]->itemType);
        self::assertSame('Limited Repertoire', $banner->records[0]->bannerName);
        self::assertSame('0.2.1', $banner->records[0]->exporterVersion);
        self::assertSame(77, $banner->records[0]->rawPayload['gacha_id'] ?? null, 'Unknown keys are kept in the raw row');
        self::assertSame('kept', $banner->records[0]->rawPayload['note'] ?? null);
    }

    public function testUnreadableRecordsAreLeftOutAndKeepTheirSlot(): void
    {
        $records = Fixture::tenPull('2026-12-10 20:00:00', 'Ten');
        $records[2]['item_name'] = '';
        $records[5]['level'] = 7;
        $records[6] = Fixture::record('2026-12-10 20:00:00', 'No level', extra: ['level' => 'gold']);

        $banner = self::banner($this->parse(Fixture::export(['1001' => Fixture::banner($records)])), '1001');

        self::assertSame(3, $banner->malformed);
        self::assertSame(10, $banner->total);
        self::assertFalse($banner->isAuthoritative(), 'A banner with unreadable records never deletes stored pulls');
        self::assertSame(
            [0, 1, 3, 4, 7, 8, 9],
            array_map(static fn (ImportedPullRecord $record): int => $record->groupPosition, $banner->records),
            'The records after an unreadable one keep their position',
        );
        self::assertStringContainsString('3 record(s) could not be read', implode(' ', $banner->warnings));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function recordsWithoutDate(): iterable
    {
        yield 'unreadable date' => [Fixture::record('yesterday', 'No date')];
        yield 'impossible date' => [Fixture::record('2026-02-30 20:00:00', 'No date')];
        yield 'no date' => [['item_name' => 'No date', 'level' => 0]];
        yield 'not a row' => ['not a row'];
        yield 'year far outside the game' => [Fixture::record('1999-12-31 23:59:59', 'No date')];
    }

    #[DataProvider('recordsWithoutDate')]
    public function testARecordWithoutDateFailsItsBanner(mixed $record): void
    {
        // Inside a 10-pull: its slot is unknown, so the positions of the next records of the second cannot be trusted
        $records = Fixture::tenPull('2026-12-10 20:00:00', 'Ten');
        array_splice($records, 4, 0, [$record]);

        $banners = $this->parse(Fixture::export([
            '1001' => Fixture::banner($records),
            '4001' => Fixture::banner([Fixture::record('2026-11-02 10:00:00', 'Debut', 0, 'Debut Performance')], 'Debut Performance'),
        ]));

        $standard = self::banner($banners, '1001');
        self::assertSame('Record #5 has no readable date: nothing of this banner was imported.', $standard->error);
        self::assertSame([], $standard->records);
        self::assertSame(11, $standard->total);
        self::assertNull(self::banner($banners, '4001')->error, 'The other banners are imported');
    }

    public function testABannerNotSortedNewestFirstFailsAlone(): void
    {
        $banners = $this->parse(Fixture::export([
            '1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')]),
            '4001' => Fixture::banner([
                Fixture::record('2026-11-01 10:00:00', 'Oldest', 0, 'Debut Performance'),
                Fixture::record('2026-11-02 10:00:00', 'Newest', 0, 'Debut Performance'),
            ], 'Debut Performance'),
        ]));

        self::assertNull(self::banner($banners, '1001')->error);
        $debut = self::banner($banners, '4001');
        self::assertSame([], $debut->records);
        self::assertSame(2, $debut->total);
        self::assertSame('The records are not sorted newest first (2026-11-02 10:00:00 comes after 2026-11-01 10:00:00): nothing of this banner was imported.', $debut->error);
    }

    public function testIncompleteDownloadsAreNotAuthoritative(): void
    {
        $banners = $this->parse(Fixture::export([
            '1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')], complete: false),
            '4001' => Fixture::banner([Fixture::record('2026-11-02 10:00:00', 'Debut', 0, 'Debut Performance')], 'Debut Performance', count: 30),
        ]));

        $standard = self::banner($banners, '1001');
        self::assertFalse($standard->complete);
        self::assertFalse($standard->isAuthoritative());
        self::assertStringContainsString('did not finish downloading', implode(' ', $standard->warnings));

        $debut = self::banner($banners, '4001');
        self::assertFalse($debut->complete, 'A count that does not match the records');
        self::assertStringContainsString('holds 1 records but announces 30', implode(' ', $debut->warnings));
    }

    public function testTheUnknownPoolIsImportedAsItsOwnBanner(): void
    {
        $banners = $this->parse(Fixture::export([
            'unknown' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one', 3, '')], null),
            '1002' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Motive A', 1, 'Standard Monologue', 'Motive')], 'Standard Monologue'),
        ]));

        $unknown = self::banner($banners, 'unknown');
        self::assertSame('Unknown banner', $unknown->name);
        self::assertSame('unknown', $unknown->records[0]->poolId);
        self::assertNull($unknown->records[0]->bannerName, 'No name anywhere');

        $monologue = self::banner($banners, '1002');
        self::assertSame('1002', $monologue->poolId, 'Pool ids stay strings');
        self::assertSame('Standard Monologue', $monologue->name);
    }

    /**
     * Pool ids are numbers or "unknown": another key would not fit the pool column, or would share its identities
     * with another spelling of the same pool (the column compares case-insensitively).
     */
    public function testABannerWithoutAGamePoolIdFailsAlone(): void
    {
        $banners = $this->parse(Fixture::export([
            '1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:00', 'Sylvie')]),
            'Unknown' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one')], null),
            str_repeat('9', 40) => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one')], null),
        ]));

        self::assertNull(self::banner($banners, '1001')->error);
        self::assertSame('Malformed banner: its pool id is not a game pool id.', self::banner($banners, 'Unknown')->error);
        self::assertSame('Malformed banner: its pool id is not a game pool id.', self::banner($banners, str_repeat('9', 32))->error, 'Cut to the column for the progress');
    }

    public function testFarTooManyRecordsInOneSecondFailTheBanner(): void
    {
        $records = array_map(static fn (int $i): array => Fixture::record('2026-12-10 20:00:00', 'Same second ' . $i), range(1, 101));

        $banner = self::banner($this->parse(Fixture::export(['1001' => Fixture::banner($records)])), '1001');

        self::assertSame('More than 100 records share the second 2026-12-10 20:00:00: nothing of this banner was imported.', $banner->error);
        self::assertSame([], $banner->records);
    }

    /**
     * "unknown" may hold a different banner in each file: even a complete download of it removes nothing.
     */
    public function testTheUnknownPoolIsNeverAuthoritative(): void
    {
        $unknown = self::banner($this->parse(Fixture::export([
            'unknown' => Fixture::banner([Fixture::record('2026-11-01 09:00:00', 'Odd one', 3, 'Limited Repertoire')], null),
        ])), 'unknown');

        self::assertTrue($unknown->complete);
        self::assertFalse($unknown->isAuthoritative());
        self::assertSame('Unknown banner (Limited Repertoire)', $unknown->name, 'Never taken for the real pool of that name');
    }

    public function testTheImporterDescribesItselfForTheSharedModal(): void
    {
        $importer = self::importer();

        self::assertSame('silver_palace_exporter', $importer::getKey());
        self::assertSame(['.json'], $importer->getAcceptedExtensions());
        self::assertSame(1, $importer->getMaxFiles(), 'One file holds every banner: the modal sends it as "file"');
        self::assertSame([SilverPalaceService::class], $importer::getSupportedGameServices());
    }
}
