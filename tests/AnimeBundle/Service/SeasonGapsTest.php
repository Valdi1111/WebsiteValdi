<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Model\ListAnimeAiringStatus;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ListAnimeType;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;
use App\AnimeBundle\Service\SeasonGaps;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The missing episodes of a season folder, or of an anime without one, on a real library: which numbers are holes, why,
 * and which anime they belong to; and the same from the records only, for the tables.
 */
class SeasonGapsTest extends AnimeDownloadTestCase
{
    private const string TEMP = '/0000-temp';
    private const string FOLDER = '/Show/Stagione 1';

    /** @var list<LibraryRecord> */
    private array $records = [];
    /** @var list<SeasonFolder> */
    private array $seasons = [];
    /** @var array<int, ListAnime> the cached list, by id */
    private array $listed = [];
    /** @var array<int, list<int>> the downloads of each anime of the list */
    private array $idsByAnime = [];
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
        self::assertSame(['count' => 0, 'episodes' => '', 'own' => 0, 'disk_read' => true], $report->summaryFor(1));
    }

    public function testAFailedDownloadSaysThatItsEpisodeAndTheOnesBeforeAreOut(): void
    {
        $season = $this->season(1);
        $this->listed(1, 12, ListAnimeAiringStatus::currently_airing);
        $this->record(1, '4', EpisodeDownloadState::error_downloading);

        $report = $this->gaps()->forSeason($season, [], $this->listed);

        self::assertSame([null, null], [$report->first, $report->last]);
        self::assertSame([['1-3', 'never_downloaded', 1], ['4', 'failed', 1], ['5-12', 'not_out', 1]], $this->rows($report));
        self::assertSame([1, 2, 3, 4], $report->holes());
    }

    public function testAFolderWithoutEpisodesHasNoGapsWhenTheListDoesNotKnowTheTotal(): void
    {
        $season = $this->season(1);
        $this->listed(1, 0);

        self::assertSame([], $this->gaps()->forSeason($season, [], $this->listed)->rows);
        // The list does not have the anime any more
        self::assertSame([], $this->gaps()->forSeason($season)->rows);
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
        self::assertSame([6], $report->numbersWith(MissingReason::never_downloaded));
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

    /**
     * The bulk download of the dashboard asks before it takes the files that are gone: they may be gone on purpose.
     */
    public function testACancelledRedownloadLeavesTheEpisodeWithItsFileMissing(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 3);
        $this->record(1, '2', EpisodeDownloadState::cancelled, completedOnce: true);

        self::assertSame([['2', 'file_missing', 1]], $this->rows($this->gaps()->forSeason($season)));
    }

    public function testACancelledDownloadLeavesAHoleAndSaysWhy(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 1, 3);
        $this->record(1, '2', EpisodeDownloadState::cancelled);

        self::assertSame([['2', 'cancelled', 1]], $this->rows($this->gaps()->forSeason($season)));
        self::assertSame([2], $this->gaps()->forTracker('myanimelist')[1]->holes());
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

    public function testEpisodesBeforeTheFirstOneCount(): void
    {
        $season = $this->season(1);
        $this->downloaded(1, 3, 4);
        $this->record(1, '1', EpisodeDownloadState::error_downloading);
        $this->record(1, '2', removed: true);
        $this->record(1, '6', EpisodeDownloadState::created);

        $report = $this->gaps()->forSeason($season);

        self::assertSame([3, 4], [$report->first, $report->last]);
        self::assertSame([['1', 'failed', 1], ['2', 'removed', 1], ['5', 'never_downloaded', 1], ['6', 'in_progress', 1]], $this->rows($report));
        self::assertSame([1, 5], $report->holes());
    }

    public function testAnAnimeWithAnOffsetStartsAfterIt(): void
    {
        $season = $this->season(1, offset: 12);
        $this->downloaded(1, 13);
        self::assertSame([], $this->gaps()->forSeason($season)->rows, 'episode 13 is its first one');

        $other = $this->season(2, offset: 2, folder: '/Other/Stagione 1');
        $this->record(2, '5', onDisk: true, folder: '/Other/Stagione 1');
        self::assertSame([3, 4], $this->gaps()->forSeason($other)->holes());
    }

    public function testANegativeOffsetStartsFromOneToo(): void
    {
        // Episode 13 of the provider is episode 1 of the folder
        $season = $this->season(1, offset: -12);
        $this->listed(1, 12);
        $this->downloaded(1, 2);

        self::assertSame([1, ...range(3, 12)], $this->gaps()->forSeason($season, [], $this->listed)->holes());
    }

    public static function airing(): iterable
    {
        yield 'finished' => [ListAnimeAiringStatus::finished_airing, 'never_downloaded', 3];
        yield 'airing' => [ListAnimeAiringStatus::currently_airing, 'not_out', 1];
        yield 'on hiatus' => [ListAnimeAiringStatus::on_hiatus, 'not_out', 1];
        yield 'unknown' => [null, 'not_out', 1];
    }

    #[DataProvider('airing')]
    public function testEpisodesAfterTheLastOneCountOnlyWhenTheAnimeHasFinishedAiring(?ListAnimeAiringStatus $airing, string $reason, int $count): void
    {
        $season = $this->season(1);
        $this->listed(1, 5, $airing);
        $this->downloaded(1, 1, 3);

        $report = $this->gaps()->forSeason($season, [], $this->listed);

        self::assertSame([['2', 'never_downloaded', 1], ['4-5', $reason, 1]], $this->rows($report));
        self::assertCount($count, $report->holes());
        self::assertSame($count, $report->summaryFor(1)['count']);
    }

    public function testAProviderThatContinuesTheNumberingSaysNothingAboutTheStart(): void
    {
        // 12 episodes for the list, numbered 13-24 on the provider: there is no episode 1 to look for
        $season = $this->season(1);
        $this->listed(1, 12);
        $this->downloaded(1, 13, 15);

        self::assertSame([['14', 'never_downloaded', 1]], $this->rows($this->gaps()->forSeason($season, [], $this->listed)));

        // The same with files added by hand
        $this->records = [];
        self::assertSame([14], $this->gaps()->forSeason($season, [], $this->listed)->holes());
    }

    public static function moreThanTheTotal(): iterable
    {
        // Episode 26 is a bonus, or an episode in two halves: the anime started at 2 at the latest
        yield 'one more than the list' => [25, range(5, 26), '2-4'];
        yield 'one more than the list, from the first one' => [25, [1, ...range(3, 26)], '2'];
        // 13 episodes up to 24: none of them can be before 12
        yield 'continued before the total' => [13, range(12, 24), ''];
        yield 'continued after the total' => [12, range(14, 20), ''];
    }

    /**
     * @param list<int> $episodes
     */
    #[DataProvider('moreThanTheTotal')]
    public function testAnEpisodeAboveTheTotalMovesTheStartOnlyAsMuchAsNeeded(int $total, array $episodes, string $missing): void
    {
        $season = $this->season(1);
        $anime = $this->listed(1, $total);
        $this->downloaded(1, ...$episodes);

        self::assertSame($missing, $this->gaps()->forSeason($season, [], $this->listed)->toArray()['episodes']);
        self::assertSame($missing, $this->gaps()->forAnime($anime)->toArray()['episodes']);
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

        $this->listed(100, 12);
        $this->listed(200, 12);
        $this->listed(300, 12, ListAnimeAiringStatus::currently_airing);

        $report = $this->gaps()->forSeason($second, [$first, $third], $this->listed);

        self::assertSame([
            ['2-10', 'never_downloaded', 100],
            ['12', 'never_downloaded', 100],
            ['14', 'failed', 200],
            ['15-23', 'never_downloaded', 200],
            ['25-26', 'never_downloaded', 300],
            ['28-36', 'not_out', 300],
        ], $this->rows($report));
        self::assertSame($failed, $report->rows[2]->downloadId);
        self::assertSame([25, 26], $report->holes(300));
        self::assertSame([['14', 'failed', 200], ['15-23', 'never_downloaded', 200]], $this->rows($report->of(200)));
        // The whole folder, and how many of them are of the anime of the row
        self::assertSame(['count' => 22, 'episodes' => '2-10, 12, 14-23, 25-26', 'own' => 2, 'disk_read' => true], $report->summaryFor(300));
    }

    public function testEachAnimeOfAFolderEndsWhereTheListSays(): void
    {
        $first = $this->season(100);
        $second = $this->season(200, offset: 24);
        $this->listed(100, 12);
        $this->listed(200, 2, ListAnimeAiringStatus::not_yet_aired);
        $this->downloaded(100, 1, 11);

        // 13-24 are of no anime of the folder
        self::assertSame([['2-10', 'never_downloaded', 100], ['12', 'never_downloaded', 100], ['25-26', 'not_out', 200]], $this->rows($this->gaps()->forSeason($first, [$second], $this->listed)));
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

    public function testTheTableReadsEveryFolderWithThreeQueriesAndNoDisk(): void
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

        self::assertSame(['findBy' => 1, 'findSeasonFolderRecords' => 1, 'list' => 1], $this->calls);
        self::assertCount(30, $reports);
        foreach ($reports as $id => $report) {
            self::assertFalse($report->diskRead);
            // Files that are not there count as available: only the check or the detail can tell
            self::assertSame(['count' => 1, 'episodes' => '2', 'own' => 1, 'disk_read' => false], $report->summaryFor($id));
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

        self::assertSame(['count' => 10, 'episodes' => '2-11', 'own' => 10, 'disk_read' => false], $reports[100]->summaryFor(100));
        self::assertSame(['count' => 10, 'episodes' => '2-11', 'own' => 0, 'disk_read' => false], $reports[200]->summaryFor(200));
    }

    public function testAnAnimeWithoutSeasonFolderIsLookedAtByItself(): void
    {
        $anime = $this->listed(1, 6);
        $this->record(1, '2', onDisk: true, folder: self::TEMP);
        // Downloaded for the other tracker, with a season folder there: its episode has the offset, the provider's has not
        $this->record(999, '15', onDisk: true, folder: '/Show/Stagione 2', tracker: 'anilist', original: '3', listedAs: 1);
        $gone = $this->record(1, '4', folder: self::TEMP);
        $this->record(1, '5', EpisodeDownloadState::rejected_provider, folder: null, file: null);
        // Of another anime
        $this->record(2, '1', onDisk: true, folder: self::TEMP);

        $report = $this->gaps()->forAnime($anime);

        self::assertTrue($report->diskRead);
        self::assertSame([['1', 'never_downloaded', 1], ['4', 'file_missing', 1], ['5-6', 'never_downloaded', 1]], $this->rows($report));
        self::assertSame($gone, $report->rows[1]->downloadId);
    }

    public function testTheFilesAddedByHandNextToItsDownloadsAreEpisodesOfAnAnimeWithoutSeasonFolder(): void
    {
        // The season folder is of the other tracker, which triggered the downloads
        $anime = $this->listed(1, 12);
        foreach (range(5, 12) as $episode) {
            $this->record(999, (string) $episode, onDisk: true, tracker: 'anilist', listedAs: 1);
        }
        foreach (range(1, 4) as $episode) {
            $this->writeFile(self::FOLDER, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $episode));
        }

        $report = $this->gaps()->forAnime($anime);

        self::assertSame([], $report->rows);
        self::assertSame([1, 12], [$report->first, $report->last]);
    }

    public function testTheFilesAddedByHandFollowTheOffsetOfTheDownloadsNextToThem(): void
    {
        $anime = $this->listed(1, 12);
        // Episodes 5 and 6 of the provider are 17 and 18 of the folder
        $this->record(999, '17', onDisk: true, tracker: 'anilist', original: '5', listedAs: 1);
        $this->record(999, '18', onDisk: true, tracker: 'anilist', original: '6', listedAs: 1);
        $this->record(1, '7', onDisk: true, folder: self::TEMP);
        $this->record(500, '14', onDisk: true, tracker: 'anilist', file: 'Other_Ep_14_SUB_ITA.mp4');
        foreach (['01', '13', '15', '25'] as $episode) {
            $this->writeFile(self::FOLDER, "Show_Ep_{$episode}_SUB_ITA.mp4");
        }
        $this->writeFile(self::TEMP, 'Another_Ep_04_SUB_ITA.mp4');

        // 13 and 15 are its episodes 1 and 3. Not its own: 1 and 25 (other seasons), 14 (a download of another anime), and
        // the file of the temp folder
        self::assertSame([['2', 'never_downloaded', 1], ['4', 'never_downloaded', 1], ['8-12', 'never_downloaded', 1]], $this->rows($this->gaps()->forAnime($anime)));
    }

    public function testTheFilesOfAnotherSeasonDoNotStretchAnAnimeWithoutSeasonFolder(): void
    {
        // The provider continues the numbering: 1-12 of the folder are of the part before
        $continued = $this->listed(1, 12);
        $this->downloaded(1, 13, 16);
        // The list does not know how many episodes it has
        $unknown = $this->listed(2, 0);
        $this->record(2, '1', onDisk: true, folder: '/Other/Stagione 1');
        $this->record(2, '4', onDisk: true, folder: '/Other/Stagione 1');
        foreach ([3, 14] as $episode) {
            $this->writeFile(self::FOLDER, "Show_Ep_{$episode}_SUB_ITA.mp4");
        }
        foreach ([2, 9] as $episode) {
            $this->writeFile('/Other/Stagione 1', "Other_Ep_{$episode}_SUB_ITA.mp4");
        }

        self::assertSame([['15', 'never_downloaded', 1]], $this->rows($this->gaps()->forAnime($continued)));
        self::assertSame([['3', 'never_downloaded', 2]], $this->rows($this->gaps()->forAnime($unknown)));
    }

    public function testAnAnimeWithoutAnyDownloadMissesEverythingThatIsOut(): void
    {
        self::assertSame([['1-12', 'never_downloaded', 1]], $this->rows($this->gaps()->forAnime($this->listed(1, 12))));
        self::assertSame([['1-12', 'not_out', 2]], $this->rows($this->gaps()->forAnime($this->listed(2, 12, ListAnimeAiringStatus::not_yet_aired))));
        self::assertSame([], $this->gaps()->forAnime($this->listed(3, 0))->rows);
        self::assertSame('film', $this->gaps()->forAnime($this->listed(4, 1)->setMediaType(ListAnimeType::movie))->skipped);
    }

    public function testAnAnimeWithoutSeasonFolderAndAnUnreachableLibrary(): void
    {
        $anime = $this->listed(1, 3);
        $this->record(1, '1', folder: self::TEMP);
        rmdir($this->libraryDir . self::TEMP);

        $report = $this->gaps()->forAnime($anime);

        self::assertFalse($report->diskRead);
        self::assertSame([['2-3', 'never_downloaded', 1]], $this->rows($report));
    }

    public function testTheListReadsEveryAnimeWithFiveQueriesAndNoDisk(): void
    {
        $this->season(100);
        $this->season(200, offset: 12);
        $this->downloaded(100, 1, 12);
        $this->downloaded(200, 14);
        $this->listed(100, 12)->setStatus(ListAnimeStatus::completed);
        $this->listed(200, 3);
        for ($id = 1; $id <= 30; $id++) {
            $this->listed($id, 4);
            $this->record($id, '2', folder: self::TEMP);
        }
        $this->listed(31, 1)->setMediaType(ListAnimeType::movie);

        $reports = $this->gaps()->forList('myanimelist', [ListAnimeStatus::watching]);

        self::assertSame(['findBy' => 1, 'findLibraryRecords' => 1, 'list' => 2, 'findIdsByAnime' => 1], $this->calls);
        self::assertSame([200, ...range(1, 31)], array_keys($reports), 'only the anime with these statuses');
        // Its own episodes, not the ones of the other anime of the folder
        self::assertSame(['count' => 2, 'episodes' => '13, 15', 'own' => 2, 'disk_read' => false], $reports[200]->summaryFor(200));
        self::assertSame(['count' => 3, 'episodes' => '1, 3-4', 'own' => 3, 'disk_read' => false], $reports[30]->summaryFor(30));
        self::assertNull($reports[31]->summaryFor(31));
    }

    public function testTheTableLooksAtTheFilesTooWhenAsked(): void
    {
        $this->season(1);
        $this->season(2, folder: '/Show 2/Stagione 1');
        $this->listed(1, 4);
        // Added by hand: no download has them
        foreach ([1, 2, 3] as $episode) {
            $this->writeFile(self::FOLDER, sprintf('Show_Ep_%02d_SUB_ITA.mp4', $episode));
        }
        // Downloaded, and no longer there
        $this->record(2, '1', folder: '/Show 2/Stagione 1');
        $this->record(2, '2', onDisk: true, folder: '/Show 2/Stagione 1');

        self::assertSame([[1, 2, 3, 4], []], array_map(static fn(SeasonGapsReport $r): array => $r->holes(), array_values($this->gaps()->forTracker('myanimelist'))));

        $this->calls = [];
        $reports = $this->gaps()->forTracker('myanimelist', readDisk: true);

        self::assertSame(['count' => 1, 'episodes' => '4', 'own' => 1, 'disk_read' => true], $reports[1]->summaryFor(1));
        self::assertSame(['count' => 1, 'episodes' => '1', 'own' => 1, 'disk_read' => true], $reports[2]->summaryFor(2));
        self::assertSame(['findBy' => 1, 'findSeasonFolderRecords' => 1, 'list' => 1], $this->calls);
    }

    public function testTheListLooksAtTheFilesTooWhenAsked(): void
    {
        // With a season folder and no download at all
        $this->season(1);
        $this->listed(1, 4);
        // Without season folder: the files next to its downloads
        $this->listed(2, 3);
        $this->record(2, '3', onDisk: true, folder: '/Other/Stagione 1');
        foreach ([self::FOLDER, '/Other/Stagione 1'] as $folder) {
            $this->writeFile($folder, 'Show_Ep_01_SUB_ITA.mp4');
        }
        // Nothing says where its files are
        $this->listed(3, 2);

        $reports = $this->gaps()->forList('myanimelist', [ListAnimeStatus::watching], readDisk: true);

        self::assertSame(['findBy' => 1, 'findLibraryRecords' => 1, 'list' => 2, 'findIdsByAnime' => 1], $this->calls);
        self::assertSame([1 => [2, 3, 4], 2 => [2], 3 => [1, 2]], array_map(static fn(SeasonGapsReport $r): array => $r->holes(), $reports));
        foreach ([1, 2] as $id) {
            self::assertSame($this->rows($id === 1 ? $this->gaps()->forSeason($this->seasons[0], [], $this->listed) : $this->gaps()->forAnime($this->listed[2])), $this->rows($reports[$id]), 'the same as the detail');
        }
    }

    public function testTheTableUsesTheDownloadsWhenTheLibraryIsUnreachable(): void
    {
        $this->season(1);
        $this->downloaded(1, 1, 3);
        rmdir($this->libraryDir . self::TEMP);

        $reports = $this->gaps()->forTracker('myanimelist', readDisk: true);

        self::assertSame(['count' => 1, 'episodes' => '2', 'own' => 1, 'disk_read' => false], $reports[1]->summaryFor(1));
    }

    private function gaps(): SeasonGaps
    {
        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findBy')->willReturnCallback(function (array $criteria): array {
            $this->calls['list'] = ($this->calls['list'] ?? 0) + 1;

            return array_values(array_filter($this->listed, static fn(ListAnime $anime): bool => in_array($anime->getId(), $criteria['id'] ?? [$anime->getId()], true)
                && in_array($anime->getStatus(), $criteria['status'] ?? [$anime->getStatus()], true)));
        });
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
        $downloads->method('findLibraryRecords')->willReturnCallback(function (): array {
            $this->calls['findLibraryRecords'] = ($this->calls['findLibraryRecords'] ?? 0) + 1;

            return $this->records;
        });
        $downloads->method('findIdsByAnime')->willReturnCallback(function (string $tracker, ?int $id = null): array {
            $this->calls['findIdsByAnime'] = ($this->calls['findIdsByAnime'] ?? 0) + 1;

            return $id === null ? $this->idsByAnime : array_intersect_key($this->idsByAnime, [$id => true]);
        });
        $downloads->method('findRecords')->willReturnCallback(fn(array $ids): array => array_values(array_filter($this->records, static fn(LibraryRecord $r): bool => in_array($r->id, $ids, true))));
        $downloads->method('findFolderRecords')->willReturnCallback(function (Library $library, string $folder): array {
            $this->calls['findFolderRecords'] = ($this->calls['findFolderRecords'] ?? 0) + 1;

            return array_values(array_filter($this->records, static fn(LibraryRecord $r): bool => $r->library === $library && $r->folder === $folder));
        });
        $scanner = new LibraryScanner(new LibraryRoots($this->libraryDir), self::TEMP);
        $calculator = new EpisodeNumberCalculator();

        return new SeasonGaps($seasons, $list, $downloads, new FolderEpisodeNumbers($downloads, $scanner, $calculator), $scanner, $calculator);
    }

    private function season(int $id, int $offset = 0, string $folder = self::FOLDER, Library $library = Library::series): SeasonFolder
    {
        return $this->seasons[] = new SeasonFolder()->setId($id)->setTracker('myanimelist')->setLibrary($library)->setFolder($folder)->setEpisodeOffset($offset);
    }

    private function listed(int $id, int $episodes, ?ListAnimeAiringStatus $airing = ListAnimeAiringStatus::finished_airing): ListAnime
    {
        return $this->listed[$id] = new ListAnime()->setId($id)->setTracker('myanimelist')->setNumEpisodes($episodes)->setAiringStatus($airing);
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
        ?string              $folder = self::FOLDER,
        string               $tracker = 'myanimelist',
        ?string              $original = null,
        ?int                 $listedAs = null,
    ): int {
        $id = count($this->records) + 1;
        $this->idsByAnime[$listedAs ?? $animeId][] = $id;
        $file ??= sprintf('Show_%d_Ep_%s_SUB_ITA.mp4', $id, $episode ?? 'x');
        if ($onDisk) {
            $this->writeFile($folder, $file);
        }
        $this->records[] = new LibraryRecord($id, $state, 'animeworld', "/play/show.abc/ep$id", $folder, $file, $episode, $original ?? $episode, $file,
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
