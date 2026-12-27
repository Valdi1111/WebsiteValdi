<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Model\ListAnimeAiringStatus;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use App\AnimeBundle\Service\SeasonFolderDetails;
use App\AnimeBundle\Service\SeasonGaps;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;

/**
 * The season folder detail on a real library: the ".plexmatch" in its four states, the other season folders of the
 * same folder (exact name only), titles from the cached list, the missing episodes (see SeasonGapsTest) and the download
 * summaries.
 */
class SeasonFolderDetailsTest extends AnimeDownloadTestCase
{
    private const string TEMP = '/0000-temp';

    /** @var list<SeasonFolder> */
    private array $seasons = [];
    /** @var list<ListAnime> */
    private array $list = [];
    /** @var list<LibraryRecord> the records of the folder */
    private array $records = [];
    /** @var list<array{tracker: string, id: int, triggerOnly: bool}> */
    private array $summaryCalls = [];
    /** @var list<array> criteria of the season folder lookups by folder */
    private array $findByCriteria = [];

    protected function setUp(): void
    {
        parent::setUp();
        // A reachable library: not empty, with its temp folder
        mkdir($this->libraryDir . self::TEMP);
    }

    public function testUnknownSeasonFolderAnswersNull(): void
    {
        $this->assertNull($this->details()->details('myanimelist', 1));
    }

    public function testThePlexmatchOfTheSeriesFolderIsRead(): void
    {
        $this->season(52991, '/SousouNoFrieren/Stagione 1');
        $this->writeFile('/SousouNoFrieren', '.plexmatch', "Title: Sousou no Frieren\n");

        $plexmatch = $this->details()->details('myanimelist', 52991)['plexmatch'];

        $this->assertSame(['folder' => '/SousouNoFrieren', 'status' => 'present', 'content' => "Title: Sousou no Frieren\n"], $plexmatch);
    }

    public function testAPlexmatchInAnotherEncodingIsStillShown(): void
    {
        $this->season(52991, '/SousouNoFrieren/Stagione 1');
        // Written by hand in Latin-1: not valid UTF-8, which JSON refuses
        $this->writeFile('/SousouNoFrieren', '.plexmatch', "Title: caf\xE9\n");

        $plexmatch = $this->details()->details('myanimelist', 52991)['plexmatch'];

        $this->assertSame('present', $plexmatch['status']);
        $this->assertSame("Title: caf?\n", $plexmatch['content']);
        $this->assertNotFalse(json_encode($plexmatch));
    }

    public function testAMissingPlexmatch(): void
    {
        $this->season(52991, '/SousouNoFrieren/Stagione 1');

        $plexmatch = $this->details()->details('myanimelist', 52991)['plexmatch'];

        $this->assertSame('missing', $plexmatch['status']);
        $this->assertSame('/SousouNoFrieren', $plexmatch['folder']);
        $this->assertNull($plexmatch['content']);
    }

    public function testNoSeriesFolderAtTheRootOrInTheTempFolder(): void
    {
        $this->season(1, '/Helck');
        $this->season(2, self::TEMP . '/Show/Stagione 1');

        $this->assertSame(['folder' => null, 'status' => 'unavailable', 'content' => null], $this->details()->details('myanimelist', 1)['plexmatch']);
        $this->assertSame('unavailable', $this->details()->details('myanimelist', 2)['plexmatch']['status']);
    }

    public function testAnUnreachableLibraryIsNotAMissingFile(): void
    {
        $this->season(52991, '/SousouNoFrieren/Stagione 1');
        // The temp folder is gone: the scanner calls the library unreachable (e.g. an unmounted disk)
        rmdir($this->libraryDir . self::TEMP);

        $plexmatch = $this->details()->details('myanimelist', 52991)['plexmatch'];

        $this->assertSame(['folder' => '/SousouNoFrieren', 'status' => 'unreachable', 'content' => null], $plexmatch);
    }

    public function testOtherSeasonFoldersOfTheSameFolderWithTheirTitles(): void
    {
        $this->season(56738, '/ShinigamiBocchanToKuroMaid/Stagione 1', 24);
        $this->season(49858, '/ShinigamiBocchanToKuroMaid/Stagione 1', 12);
        // The collation would also return a folder that differs only by case: not the same folder on disk
        $this->season(40000, '/shinigamibocchantokuromaid/stagione 1', 0);
        $this->listed(56738, 'Shinigami Bocchan to Kuro Maid 3rd Season');
        $this->listed(49858, 'Shinigami Bocchan to Kuro Maid 2nd Season');

        $details = $this->details()->details('myanimelist', 56738);

        $this->assertSame('Shinigami Bocchan to Kuro Maid 3rd Season', $details['title']);
        $this->assertSame([['id' => 49858, 'title' => 'Shinigami Bocchan to Kuro Maid 2nd Season', 'episode_offset' => 12]], $details['shared']);
    }

    public function testOnlyTheSameTrackerSharesTheFolder(): void
    {
        $this->season(56738, '/ShinigamiBocchanToKuroMaid/Stagione 1', 24);
        // The same folder on the other tracker (the same series mapped twice): not another part of this one
        $this->seasons[] = new SeasonFolder()->setId(160205)->setTracker('anilist')->setFolder('/ShinigamiBocchanToKuroMaid/Stagione 1')->setEpisodeOffset(0);

        $this->assertSame([], $this->details()->details('myanimelist', 56738)['shared']);
        $this->assertSame([['tracker' => 'myanimelist', 'library' => Library::series, 'folder' => '/ShinigamiBocchanToKuroMaid/Stagione 1']], $this->findByCriteria);
    }

    public function testAnAnimeNoLongerInTheListHasNoTitle(): void
    {
        $this->season(52991, '/SousouNoFrieren/Stagione 1');

        $this->assertNull($this->details()->details('myanimelist', 52991)['title']);
    }

    public function testTheSeasonFolderCountsOnlyTheDownloadsItAppliesTo(): void
    {
        $this->season(52991, '/SousouNoFrieren/Stagione 1');

        $downloads = $this->details()->details('myanimelist', 52991)['downloads'];

        $this->assertSame([['tracker' => 'myanimelist', 'id' => 52991, 'triggerOnly' => true]], $this->summaryCalls);
        $this->assertSame(28, $downloads['total']);
        $this->assertSame(['completed' => 26, 'error_downloading' => 2], $downloads['by_state']);
        $this->assertSame(SeasonFolderDetails::RECENT_DOWNLOADS, $downloads['limit']);
        // Enum states become their values
        $this->assertSame('completed', $downloads['recent'][0]['state']);
    }

    public function testTheAnimeSummaryCountsEveryTracker(): void
    {
        $this->details()->downloadsSummary('anilist', 154587, false);

        $this->assertSame([['tracker' => 'anilist', 'id' => 154587, 'triggerOnly' => false]], $this->summaryCalls);
    }

    public function testTheMissingEpisodesOfTheFolder(): void
    {
        $this->season(49858, '/Show/Stagione 1');
        $this->season(56738, '/Show/Stagione 1', 12);
        $this->listed(49858, 'Show');
        $this->listed(56738, 'Show 2nd Season', 12);
        foreach ([[49858, '12'], [56738, '14']] as $i => [$anime, $episode]) {
            $this->writeFile('/Show/Stagione 1', "Show_Ep_$episode.mp4");
            $this->records[] = new LibraryRecord($i + 1, EpisodeDownloadState::completed, 'animeworld', "/play/show/$i", '/Show/Stagione 1', "Show_Ep_$episode.mp4", $episode, $episode, null, true, 'myanimelist', $anime);
        }

        $missing = $this->details()->details('myanimelist', 49858)['missing'];

        $this->assertTrue($missing['disk_read']);
        $this->assertSame('1-11, 13', $missing['episodes']);
        // Episode 13 is the first one of the anime that starts after 12, whose 12 episodes end at 24
        $this->assertSame([['1-11', 49858], ['13', 56738], ['15-24', 56738]], array_map(static fn(array $row): array => [$row['episodes'], $row['anime_id']], $missing['rows']));
        $this->assertSame('not_out', $missing['rows'][2]['reason']);
    }

    public function testTheMissingEpisodesOfOneAnime(): void
    {
        $this->season(49858, '/Show/Stagione 1');
        $this->season(56738, '/Show/Stagione 1', 2);
        $this->listed(49858, 'Show', 2, ListAnimeAiringStatus::finished_airing);
        $this->listed(56738, 'Show 2nd Season', 2, ListAnimeAiringStatus::finished_airing);
        $this->listed(1, 'No season folder', 3, ListAnimeAiringStatus::finished_airing);

        $this->assertSame([3, 4], $this->details()->animeGaps('myanimelist', 56738)->holes(), 'not the ones of the other anime of the folder');
        $this->assertSame([1, 2, 3], $this->details()->animeGaps('myanimelist', 1)->holes());
        $this->assertNull($this->details()->animeGaps('myanimelist', 2), 'neither a season folder nor in the list');
    }

    private function details(): SeasonFolderDetails
    {
        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findOneBy')->willReturnCallback(fn(array $criteria): ?SeasonFolder => array_find(
            $this->seasons,
            static fn(SeasonFolder $s): bool => $s->getTracker() === $criteria['tracker'] && $s->getId() === $criteria['id'],
        ));
        // Case-insensitive, as the database collation
        $seasons->method('findBy')->willReturnCallback(function (array $criteria): array {
            $this->findByCriteria[] = $criteria;

            return array_values(array_filter(
                $this->seasons,
                static fn(SeasonFolder $s): bool => $s->getTracker() === $criteria['tracker'] && strcasecmp((string) $s->getFolder(), $criteria['folder']) === 0,
            ));
        });

        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findBy')->willReturnCallback(fn(array $criteria): array => array_values(array_filter(
            $this->list,
            static fn(ListAnime $a): bool => $a->getTracker() === $criteria['tracker'] && in_array($a->getId(), $criteria['id'], true),
        )));
        $list->method('findOneBy')->willReturnCallback(fn(array $criteria): ?ListAnime => array_find(
            $this->list,
            static fn(ListAnime $a): bool => $a->getTracker() === $criteria['tracker'] && $a->getId() === $criteria['id'],
        ));

        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('countSeriesDownloadsByState')->willReturnCallback(function (string $tracker, int $id, bool $triggerOnly): array {
            $this->summaryCalls[] = ['tracker' => $tracker, 'id' => $id, 'triggerOnly' => $triggerOnly];

            return ['completed' => 26, 'error_downloading' => 2];
        });
        $downloads->method('findRecentSeriesDownloads')->willReturn([
            ['id' => 1093, 'provider' => 'animeworld', 'episode' => '28', 'state' => EpisodeDownloadState::completed, 'folder' => '/SousouNoFrieren/Stagione 1',
                'file' => 'SousouNoFrieren_Ep_28_SUB_ITA.mp4', 'created' => null, 'completed' => null, 'removed_at' => null],
        ]);

        $downloads->method('findFolderRecords')->willReturnCallback(fn(): array => $this->records);

        $scanner = new LibraryScanner(new LibraryRoots($this->libraryDir), self::TEMP);
        $calculator = new EpisodeNumberCalculator();
        $gaps = new SeasonGaps($seasons, $list, $downloads, new FolderEpisodeNumbers($downloads, $scanner, $calculator), $scanner, $calculator);

        return new SeasonFolderDetails($seasons, $list, $downloads, new LibraryFiles(new LibraryRoots($this->libraryDir)), $scanner, $gaps, self::TEMP);
    }

    private function season(int $id, string $folder, int $offset = 0): void
    {
        $this->seasons[] = new SeasonFolder()->setId($id)->setTracker('myanimelist')->setFolder($folder)->setEpisodeOffset($offset);
    }

    private function listed(int $id, string $title, int $numEpisodes = 0, ?ListAnimeAiringStatus $airing = null): void
    {
        $this->list[] = new ListAnime()->setId($id)->setTracker('myanimelist')->setTitle($title)->setNumEpisodes($numEpisodes)->setAiringStatus($airing);
    }
}
