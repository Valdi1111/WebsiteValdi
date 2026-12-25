<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;
use App\AnimeBundle\Service\SeasonGaps;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The missing episodes of a season folder on a real library: which numbers are holes, why, and which anime they belong
 * to; and the same from the records only, for the table.
 */
class SeasonGapsTest extends AnimeDownloadTestCase
{
    private const string TEMP = '/0000-temp';
    private const string FOLDER = '/Show/Stagione 1';

    /** @var list<LibraryRecord> */
    private array $records = [];
    /** @var list<SeasonFolder> */
    private array $seasons = [];
    /** @var array<string, int> repository calls, by method */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A reachable library: not empty, with its temp folder
        mkdir($this->libraryDir . self::TEMP);
    }

    public static function ranges(): iterable
    {
        yield 'none' => [[], ''];
        yield 'one' => [[8], '8'];
        yield 'two in a row' => [[8, 9], '8-9'];
        yield 'mixed' => [[1, 8, 11, 12, 13, 16], '1, 8, 11-13, 16'];
    }

    /**
     * @param list<int> $numbers
     */
    #[DataProvider('ranges')]
    public function testNumbersAreShownAsRanges(array $numbers, string $expected): void
    {
        self::assertSame($expected, SeasonGapsReport::ranges($numbers));
    }

    public function testNeverDownloadedEpisodesAreGroupedInRanges(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 2, 5, 7);

        $report = $this->gaps()->forSeason($season);

        self::assertTrue($report->diskRead);
        self::assertSame([1, 7], [$report->first, $report->last]);
        self::assertSame([3, 4, 6], $report->holes());
        self::assertSame([['3-4', 'never_downloaded', 1], ['6', 'never_downloaded', 1]], $this->rows($report));
        self::assertSame('3-4, 6', $report->toArray()['episodes']);
        self::assertSame(3, $report->toArray()['count']);
    }

    public function testACompleteFolderHasNoGaps(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 2, 3);

        $report = $this->gaps()->forSeason($season);

        self::assertSame([], $report->rows);
        self::assertSame(['count' => 0, 'episodes' => '', 'own' => 0], $report->summaryFor(1));
        self::assertNull($report->toArray()['starts_at']);
    }

    public function testAFolderWithoutKnownEpisodesHasNoRange(): void
    {
        $season = $this->season(1);
        $this->record(1, '4', EpisodeDownloadState::error_downloading);

        $report = $this->gaps()->forSeason($season);

        self::assertNull($report->first);
        self::assertSame([], $report->rows);
        self::assertNull($report->toArray()['after']);
    }

    public function testAMultiEpisodeFileCoversAllItsNumbers(): void
    {
        $season = $this->season(1);
        $this->record(1, '1-3', onDisk: true);
        $this->record(1, '6', onDisk: true);

        self::assertSame([4, 5], $this->gaps()->forSeason($season)->holes());
    }

    public function testDecimalsAndTextsAreNeitherHolesNorEpisodes(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 3);
        $this->record(1, '2.5', onDisk: true);
        $this->record(1, '9.5', onDisk: true);
        $this->record(1, 'OVA', onDisk: true);
        $this->record(1, null, onDisk: true);

        $report = $this->gaps()->forSeason($season);

        self::assertSame([2], $report->holes(), '2.5 does not fill 2, 9.5 does not stretch the range');
        self::assertSame(3, $report->last);
    }

    public function testAnImpossibleNumberDoesNotStretchTheRange(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 3, 20240101);

        self::assertSame(3, $this->gaps()->forSeason($season)->last);
    }

    public function testAResolutionOrADateAfterTheEpisodeIsNoRange(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 8);
        $this->writeFile(self::FOLDER, 'Show_Ep_05-1080p_SUB_ITA.mp4');
        $this->writeFile(self::FOLDER, 'Show_Ep_03-20241231.mkv');
        $this->record(1, '6-1080', onDisk: true);

        $report = $this->gaps()->forSeason($season);

        self::assertSame([1, 8], [$report->first, $report->last]);
        // Episodes 3, 5 and 6 are there; nothing else is hidden by them
        self::assertSame([2, 4, 7], $report->holes());
    }

    public function testEveryReasonHasItsOwnRow(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 8);
        $failed = $this->record(1, '2', EpisodeDownloadState::error_starting);
        $queued = $this->record(1, '3', EpisodeDownloadState::created);
        $gone = $this->record(1, '4');
        $removed = $this->record(1, '5', removed: true);
        $refused = $this->record(1, '6', EpisodeDownloadState::rejected_provider);
        $downloading = $this->record(1, '7', EpisodeDownloadState::downloading);

        $report = $this->gaps()->forSeason($season);

        self::assertSame([
            [[2], MissingReason::failed, $failed],
            [[3], MissingReason::in_progress, $queued],
            [[4], MissingReason::file_missing, $gone],
            [[5], MissingReason::removed, $removed],
            // The refused download does not count: the episode was never downloaded
            [[6], MissingReason::never_downloaded, null],
            [[7], MissingReason::in_progress, $downloading],
        ], array_map(static fn($row): array => [$row->numbers, $row->reason, $row->downloadId], $report->rows));
        self::assertNotNull($refused);
        // On its way, or removed on purpose: listed, but not missing
        self::assertSame([2, 4, 6], $report->holes());
        self::assertSame([6], $report->holes(reason: MissingReason::never_downloaded));
        self::assertSame(['episodes' => '2', 'count' => 1, 'reason' => 'failed', 'hole' => true, 'anime_id' => 1, 'download_id' => $failed, 'state' => 'error_starting'], $report->toArray()['rows'][0]);
        self::assertFalse($report->toArray()['rows'][3]['hole']);
    }

    public function testAnotherDownloadOrAFileMakesTheEpisodeAvailable(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 5);
        $this->record(1, '2', EpisodeDownloadState::error_downloading, file: 'Show_Ep_02_v1.mp4');
        $this->record(1, '2', onDisk: true, file: 'Show_Ep_02_v2.mp4');
        // Added by hand, without any download
        $this->writeFile(self::FOLDER, 'Show_Ep_03_SUB_ITA.mkv');
        $this->writeFile(self::FOLDER, 'Show_Ep_04_SUB_ITA.srt');

        self::assertSame([4], $this->gaps()->forSeason($season)->holes(), 'a subtitle is no episode');
    }

    public function testAFileWithoutRecordAlsoStretchesTheRange(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 3);
        $this->writeFile(self::FOLDER, 'Show_Ep_01_SUB_ITA.mp4');
        $this->writeFile(self::FOLDER, 'Show_Ep_05_SUB_ITA.mp4');

        $report = $this->gaps()->forSeason($season);

        self::assertSame([1, 5], [$report->first, $report->last]);
        self::assertSame([2, 4], $report->holes());
    }

    public function testTheMostUsefulReasonWinsWhenAnEpisodeHasMoreDownloads(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 4);
        $this->record(1, '2', removed: true, file: 'a.mp4');
        $failed = $this->record(1, '2', EpisodeDownloadState::error_downloading, file: 'b.mp4');
        $this->record(1, '3', EpisodeDownloadState::error_downloading, file: 'c.mp4');
        $queued = $this->record(1, '3', EpisodeDownloadState::created, file: 'd.mp4');

        $rows = $this->gaps()->forSeason($season)->rows;

        self::assertSame([[MissingReason::failed, $failed], [MissingReason::in_progress, $queued]], array_map(static fn($row): array => [$row->reason, $row->downloadId], $rows));
    }

    public function testAFailedRedownloadKeepsTheOldFile(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 3);
        $this->record(1, '2', EpisodeDownloadState::error_downloading, onDisk: true, completedOnce: true);

        self::assertSame([], $this->gaps()->forSeason($season)->rows);
        // From the records only: it completed once, and nothing says that its file is gone
        self::assertSame([], $this->gaps()->forTracker('myanimelist')[1]->rows);
    }

    public function testOnlyCompletedDownloadsStretchTheRange(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 3, 4);
        $this->record(1, '1', EpisodeDownloadState::error_downloading);
        $this->record(1, '2', removed: true);
        $this->record(1, '6', EpisodeDownloadState::created);

        $report = $this->gaps()->forSeason($season);

        self::assertSame([3, 4], [$report->first, $report->last]);
        self::assertSame([], $report->rows);
    }

    public function testWhatComesBeforeAndAfterIsOnlyInformation(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 10, 12);

        $json = $this->gaps()->forSeason($season, [], [1 => 24])->toArray();

        self::assertSame(1, $json['count']);
        self::assertSame(10, $json['starts_at']);
        self::assertSame(['count' => 12, 'episodes' => '13-24', 'total' => 24], $json['after']);
        // 0: the list does not know how many episodes the anime has
        self::assertNull($this->gaps()->forSeason($season, [], [1 => 0])->toArray()['after']);
        self::assertSame('13', $this->gaps()->forSeason($season, [], [1 => 13])->toArray()['after']['episodes']);
        self::assertNull($this->gaps()->forSeason($season, [], [1 => 12])->toArray()['after']);
    }

    public function testAnAnimeWithAnOffsetStartsAfterIt(): void
    {
        $season = $this->season(1, offset: 12);
        $this->downloaded(1, 13);
        self::assertNull($this->gaps()->forSeason($season)->toArray()['starts_at'], 'episode 13 is its first one');

        $other = $this->season(2, offset: 2, folder: '/Other/Stagione 1');
        $this->record(2, '5', onDisk: true, folder: '/Other/Stagione 1');
        self::assertSame(5, $this->gaps()->forSeason($other)->toArray()['starts_at']);
    }

    public function testASharedFolderIsLookedAtAsAWholeAndEachHoleHasItsAnime(): void
    {
        $first = $this->season(100);
        $second = $this->season(200, offset: 12);
        $third = $this->season(300, offset: 24);
        $this->downloaded(100, 1, 11);
        $this->downloaded(200, 13, 24);
        $this->downloaded(300, 27);
        $failed = $this->record(200, '14', EpisodeDownloadState::error_downloading);

        $report = $this->gaps()->forSeason($second, [$first, $third], [100 => 12, 200 => 12, 300 => 12]);

        self::assertSame([
            ['2-10', 'never_downloaded', 100],
            ['12', 'never_downloaded', 100],
            ['14', 'failed', 200],
            ['15-23', 'never_downloaded', 200],
            ['25-26', 'never_downloaded', 300],
        ], $this->rows($report));
        self::assertSame($failed, $report->rows[2]->downloadId);
        self::assertSame([25, 26], $report->holes(300));
        self::assertSame(36, $report->total);
        // The whole folder, and how many of them are of the anime of the row
        self::assertSame(['count' => 22, 'episodes' => '2-10, 12, 14-23, 25-26', 'own' => 2], $report->summaryFor(300));
    }

    public function testWithTheSameOffsetTheAnimeStartsAtItsFirstEpisode(): void
    {
        // The provider continues the numbering by itself: both have offset 0
        $first = $this->season(200);
        $second = $this->season(100);
        $this->downloaded(200, 1, 3);
        $this->downloaded(100, 5, 7);

        self::assertSame([['2', 'never_downloaded', 200], ['4', 'never_downloaded', 200], ['6', 'never_downloaded', 100]], $this->rows($this->gaps()->forSeason($first, [$second])));
    }

    public function testNoAnimeStartsThatLow(): void
    {
        $season = $this->season(1, offset: 12);
        // Numbered before the offset was set
        $this->downloaded(1, 1, 14);

        self::assertSame([['2-12', 'never_downloaded', null], ['13', 'never_downloaded', 1]], $this->rows($this->gaps()->forSeason($season)));
    }

    public function testADownloadOfAnotherTrackerFillsTheFolderToo(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 4);
        $this->record(999, '2', onDisk: true, tracker: 'anilist');
        $this->record(999, '3', EpisodeDownloadState::error_downloading, tracker: 'anilist');

        // Its anime is of the other tracker: the offsets tell the one of this tracker
        self::assertSame([['3', 'failed', 1]], $this->rows($this->gaps()->forSeason($season)));
    }

    public function testAnAnimeWithoutSeasonFolderIsStillTheOneOfItsDownloads(): void
    {
        $first = $this->season(100);
        $second = $this->season(200, offset: 12);
        $this->downloaded(100, 1, 4);
        $this->downloaded(200, 13);
        // Its season folder was deleted, leaving the files and the downloads here
        $this->record(123, '2', EpisodeDownloadState::error_downloading);
        $this->record(123, '3');

        self::assertSame([
            ['2', 'failed', 123],
            ['3', 'file_missing', 123],
            ['5-12', 'never_downloaded', 100],
        ], $this->rows($this->gaps()->forSeason($first, [$second])));
    }

    public function testFilmsAndTheTempFolderAreSkipped(): void
    {
        $film = $this->season(1, folder: '/Suzume (2022)', library: Library::films);
        $temp = $this->season(2, folder: self::TEMP);
        $below = $this->season(3, folder: self::TEMP . '/Show');
        $this->downloaded(1, 1, 3);

        self::assertSame('film', $this->gaps()->forSeason($film)->skipped);
        self::assertSame('temp', $this->gaps()->forSeason($temp)->skipped);
        self::assertSame('temp', $this->gaps()->forSeason($below)->skipped);
        self::assertSame([], $this->calls, 'nothing to read');
        self::assertNull($this->gaps()->forSeason($film)->summaryFor(1));
        self::assertSame(['film', 'temp', 'temp'], array_values(array_map(static fn(SeasonGapsReport $r): ?string => $r->skipped, $this->gaps()->forTracker('myanimelist'))));
    }

    public function testAnUnreachableLibraryDoesNotMakeEveryFileMissing(): void
    {
        $season = $this->season(1);
        $this->record(1, '1');
        $this->record(1, '3');
        rmdir($this->libraryDir . self::TEMP);

        $report = $this->gaps()->forSeason($season);

        self::assertFalse($report->diskRead);
        self::assertSame([['2', 'never_downloaded', 1]], $this->rows($report));
    }

    public function testAFolderThatDoesNotExistHasOnlyMissingFiles(): void
    {
        $season = $this->season(1);
        $this->record(1, '1');
        $this->record(1, '3');

        self::assertSame([['1', 'file_missing', 1], ['2', 'never_downloaded', 1], ['3', 'file_missing', 1]], $this->rows($this->gaps()->forSeason($season)));
    }

    public function testTheTableReadsEveryFolderWithTwoQueriesAndNoDisk(): void
    {
        for ($id = 1; $id <= 30; $id++) {
            $this->season($id, folder: "/Show $id/Stagione 1");
            $this->record($id, '1', folder: "/Show $id/Stagione 1");
            $this->record($id, '3', folder: "/Show $id/Stagione 1");
        }
        // Same folder for the collation only
        $this->record(1, '2', folder: '/show 1/stagione 1');
        // Would complete the folder, but the table does not look at the files
        $this->writeFile('/Show 2/Stagione 1', 'Show_Ep_02_SUB_ITA.mp4');

        $reports = $this->gaps()->forTracker('myanimelist');

        self::assertSame(['findBy' => 1, 'findSeasonFolderRecords' => 1], $this->calls);
        self::assertCount(30, $reports);
        foreach ($reports as $id => $report) {
            self::assertFalse($report->diskRead);
            // Files that are not there count as available: only the check or the detail can tell
            self::assertSame(['count' => 1, 'episodes' => '2', 'own' => 1], $report->summaryFor($id));
        }
    }

    public function testTheTableGivesTheSameGapsToEveryAnimeOfAFolder(): void
    {
        $this->season(100);
        $this->season(200, offset: 12);
        $this->downloaded(100, 1, 12);
        $this->downloaded(200, 13, 15);
        $this->record(200, '14', removed: true);

        $reports = $this->gaps()->forTracker('myanimelist');

        self::assertSame(['count' => 10, 'episodes' => '2-11', 'own' => 10], $reports[100]->summaryFor(100));
        self::assertSame(['count' => 10, 'episodes' => '2-11', 'own' => 0], $reports[200]->summaryFor(200));
    }

    private function gaps(): SeasonGaps
    {
        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findBy')->willReturnCallback(function (): array {
            $this->calls['findBy'] = ($this->calls['findBy'] ?? 0) + 1;

            return $this->seasons;
        });
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findSeasonFolderRecords')->willReturnCallback(function (): array {
            $this->calls['findSeasonFolderRecords'] = ($this->calls['findSeasonFolderRecords'] ?? 0) + 1;

            return $this->records;
        });
        $downloads->method('findFolderRecords')->willReturnCallback(function (Library $library, string $folder): array {
            $this->calls['findFolderRecords'] = ($this->calls['findFolderRecords'] ?? 0) + 1;

            return array_values(array_filter($this->records, static fn(LibraryRecord $r): bool => $r->library === $library && $r->folder === $folder));
        });
        $scanner = new LibraryScanner(new LibraryRoots($this->libraryDir), self::TEMP);
        $calculator = new EpisodeNumberCalculator();

        return new SeasonGaps($seasons, $downloads, new FolderEpisodeNumbers($downloads, $scanner, $calculator), $scanner, $calculator);
    }

    private function season(int $id, int $offset = 0, string $folder = self::FOLDER, Library $library = Library::series): SeasonFolder
    {
        return $this->seasons[] = new SeasonFolder()->setId($id)->setTracker('myanimelist')->setLibrary($library)->setFolder($folder)->setEpisodeOffset($offset);
    }

    /**
     * Completed downloads of an anime with their files on disk.
     */
    private function downloaded(int $animeId, int ...$episodes): void
    {
        foreach ($episodes as $episode) {
            $this->record($animeId, (string) $episode, onDisk: true);
        }
    }

    private function record(
        int                  $animeId,
        ?string              $episode,
        EpisodeDownloadState $state = EpisodeDownloadState::completed,
        bool                 $onDisk = false,
        bool                 $removed = false,
        bool                 $completedOnce = false,
        ?string              $file = null,
        string               $folder = self::FOLDER,
        string               $tracker = 'myanimelist',
    ): int {
        $id = count($this->records) + 1;
        $file ??= sprintf('Show_%d_Ep_%s_SUB_ITA.mp4', $id, $episode ?? 'x');
        if ($onDisk) {
            $this->writeFile($folder, $file);
        }
        $this->records[] = new LibraryRecord($id, $state, 'animeworld', "/play/show.abc/ep$id", $folder, $file, $episode, $episode, $file,
            $completedOnce || $state === EpisodeDownloadState::completed, $tracker, $animeId, $removed ? new \DateTimeImmutable() : null);

        return $id;
    }

    /**
     * @return list<array{0: string, 1: string, 2: ?int}> episodes, reason and anime of each row
     */
    private function rows(SeasonGapsReport $report): array
    {
        return array_map(static fn(array $row): array => [$row['episodes'], $row['reason'], $row['anime_id']], $report->toArray()['rows']);
    }
}
