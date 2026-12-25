<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\ListAnimeType;
use App\AnimeBundle\Model\Tracker\TrackerAnimeNode;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;
use App\AnimeBundle\Service\Reorganization\SeasonFolderSuggester;
use App\AnimeBundle\Service\SeasonOneResolver;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Folder and offset suggestions of the season folder dialog, on a real temporary library: series folders from the
 * anime's own and related season folders and from the provider file name, "Continue" for every season folder, new
 * seasons and series, and the cases where the offset is only a guess.
 */
class SeasonFolderSuggesterTest extends AnimeDownloadTestCase
{
    private const int ID = 3000;
    private const string TEMP = '/0000-temp';

    /** @var list<EpisodeDownload> downloads of the anime */
    private array $series = [];
    /** @var list<EpisodeDownload> downloads of other anime */
    private array $others = [];
    private ?SeasonFolder $own = null;
    /** @var list<SeasonFolder> season folders of other anime */
    private array $associations = [];
    /** @var array<int, TrackerAnimeNode> the tracker chain of the anime, by id */
    private array $chain = [];
    private ?string $chainError = null;
    private ?ListAnime $listed = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->series = [];
        $this->others = [];
        $this->own = null;
        $this->associations = [];
        $this->chain = [];
        $this->chainError = null;
        $this->listed = null;
        $this->folders(self::TEMP);
    }

    public function testAMovieStartsOnTheFilmsLibraryWithItsTitleAndYear(): void
    {
        $this->filmDir = dirname($this->libraryDir) . '/films';
        new Filesystem()->mkdir($this->filmDir . '/Other (2020)');
        $this->listed = new ListAnime()->setId(self::ID)->setTracker('myanimelist')->setTitle('Kaguya-sama wa Kokurasetai: First Kiss wa Owaranai')->setMediaType(ListAnimeType::movie);
        $this->chain[self::ID] = new TrackerAnimeNode(self::ID, 'Kaguya-sama wa Kokurasetai: First Kiss wa Owaranai', 'movie', '2022-12-17', 'https://myanimelist.net/anime/' . self::ID);

        $result = $this->suggest();

        self::assertTrue($result['films_enabled']);
        self::assertSame('films', $result['library']);
        self::assertSame(['folder' => '/Kaguya-sama wa Kokurasetai First Kiss wa Owaranai (2022)', 'title' => 'Kaguya-sama wa Kokurasetai: First Kiss wa Owaranai', 'year' => '2022', 'exists' => false, 'parts' => false], $result['film']);

        // An existing folder is said; a tracker that gives no date leaves the year to the user
        new Filesystem()->mkdir($this->filmDir . '/Kaguya-sama wa Kokurasetai First Kiss wa Owaranai');
        $this->chain[self::ID] = new TrackerAnimeNode(self::ID, 'Kaguya', 'movie', null, 'https://myanimelist.net/anime/' . self::ID);
        self::assertSame(['/Kaguya-sama wa Kokurasetai First Kiss wa Owaranai', null, true], array_values(array_intersect_key($this->suggest()['film'], array_flip(['folder', 'year', 'exists']))));
    }

    public function testTheLibraryOfTheSeasonFolderWinsAndASeriesStaysOnTheSeriesLibrary(): void
    {
        $this->filmDir = dirname($this->libraryDir) . '/films';
        new Filesystem()->mkdir($this->filmDir);
        $this->chain[self::ID] = new TrackerAnimeNode(self::ID, 'Show', 'tv', '2020-01-01', 'https://myanimelist.net/anime/' . self::ID);
        self::assertSame('series', $this->suggest()['library']);
        self::assertSame('/Show (2020)', $this->suggest()['film']['folder'], 'the film folder is there for an OVA the user moves');

        // A special kept as a film, and a film season folder never gives series folders
        $this->own = new SeasonFolder()->setId(self::ID)->setTracker('myanimelist')->setLibrary(Library::films)->setFolder('/Show Special (2020)')->setEpisodeOffset(0);
        $result = $this->suggest();
        self::assertSame('films', $result['library']);
        self::assertNotContains('/', array_column($result['series_folders'], 'folder'));
        self::assertSame([], array_filter($result['series_folders'], static fn(array $f): bool => $f['source'] === 'current'));
    }

    public function testTheFilmFolderIsTheAnimesOwnEvenWithAnEarlierSeasonAssociated(): void
    {
        $this->filmDir = dirname($this->libraryDir) . '/films';
        new Filesystem()->mkdir($this->filmDir);
        $this->folders('/Show/Stagione 1');
        $this->chain[self::ID] = new TrackerAnimeNode(self::ID, 'Show the Movie', 'movie', '2023-05-01', 'https://myanimelist.net/anime/' . self::ID);
        // The TV season before it has a season folder: its node must not be taken for the film's
        $this->related(2002, 'Show', '/Show/Stagione 1', '2019-01-01');
        $this->chain[2002] = new TrackerAnimeNode(2002, 'Show', 'tv', '2019-01-01', 'https://myanimelist.net/anime/2002');

        $result = $this->suggest();

        self::assertSame('films', $result['library']);
        self::assertSame('/Show the Movie (2023)', $result['film']['folder']);
        self::assertContains('/Show', array_column($result['series_folders'], 'folder'));
    }

    public function testWithoutFilmsLibraryNothingAboutFilms(): void
    {
        $this->listed = new ListAnime()->setId(self::ID)->setTracker('myanimelist')->setTitle('Show Movie')->setMediaType(ListAnimeType::movie);

        $result = $this->suggest();

        self::assertFalse($result['films_enabled']);
        self::assertSame('series', $result['library']);
        self::assertNull($result['film']);
    }

    public function testDrStoneCanContinueAnySeasonOfTheSeries(): void
    {
        // Season 4 was downloaded first; now season 3 part 3, whose prequel (part 2) is in "Stagione 3" with 21-22
        $this->folders('/DrStone/Stagione 3', '/DrStone/Stagione 4');
        $this->others = [
            $this->record(2002, '21', '/DrStone/Stagione 3'),
            $this->record(2002, '22', '/DrStone/Stagione 3'),
            $this->record(2004, '12', '/DrStone/Stagione 4'),
        ];
        $this->related(2002, 'Dr. Stone: New World Part 2', '/DrStone/Stagione 3', '2023-10-12');
        $this->series = [$this->own('1', 'DrStoneScienceFuture_Ep_01_SUB_ITA.mp4')];

        $result = $this->suggest();

        self::assertSame([
            ['folder' => '/DrStone', 'source' => 'related', 'exists' => true, 'anime' => ['id' => 2002, 'title' => 'Dr. Stone: New World Part 2']],
            ['folder' => '/DrStoneScienceFuture', 'source' => 'file_name', 'exists' => false, 'anime' => null],
        ], $result['series_folders']);
        self::assertSame([
            ['continue', '/DrStone/Stagione 4', 12, '12', null],
            ['continue', '/DrStone/Stagione 3', 22, '22', null],
            ['new_season', '/DrStone/Stagione 5', 0, null, null],
            ['new_series', '/DrStoneScienceFuture/Stagione 1', 0, null, null],
        ], $this->summary($result));
        self::assertSame('1', $result['first_episode']);
        self::assertSame('DrStoneScienceFuture', $result['provider_name']);
        self::assertNull($result['tracker_error']);
        self::assertNull($result['unreachable']);
    }

    public function testAProviderThatContinuesTheNumberingNeedsNoOffset(): void
    {
        $this->folders('/Show/Stagione 1');
        $this->others = [$this->record(2001, '12', '/Show/Stagione 1')];
        $this->related(2001, 'Show', '/Show/Stagione 1');

        // The provider numbers part 2 from 13: right after the folder's 12
        $this->series = [$this->own('13', 'Show2_Ep_13_SUB_ITA.mp4'), $this->own('14', 'Show2_Ep_14_SUB_ITA.mp4')];
        self::assertSame(['continue', '/Show/Stagione 1', 0, '12', null], $this->summary($this->suggest())[0]);

        // From 20: still after the folder's episodes, but with a gap, so the offset is a guess
        $this->series = [$this->own('20', 'Show2_Ep_20_SUB_ITA.mp4')];
        self::assertSame(['continue', '/Show/Stagione 1', 0, '12', 'first_episode'], $this->summary($this->suggest())[0]);
    }

    public function testARangeCountsWithItsEndAndAHalfEpisodeIsRoundedDown(): void
    {
        $this->folders('/Show/Stagione 1', '/Show/Stagione 2');
        $this->others = [
            $this->record(2001, '23-24', '/Show/Stagione 1')->setEpisodes([23, 24]),
            $this->record(2002, '12.5', '/Show/Stagione 2')->setEpisodes([12.5]),
        ];
        $this->related(2001, 'Show', '/Show/Stagione 1');
        $this->series = [$this->own('1', 'Show3_Ep_01_SUB_ITA.mp4')];

        $summary = $this->summary($this->suggest());

        self::assertContains(['continue', '/Show/Stagione 1', 24, '24', null], $summary);
        self::assertContains(['continue', '/Show/Stagione 2', 12, '12.5', null], $summary);
    }

    public function testTheOffsetIsOnlyAGuessWithoutDownloadsOrWithALateFirstEpisode(): void
    {
        $this->folders('/Show/Stagione 1');
        $this->others = [$this->record(2001, '12', '/Show/Stagione 1')];
        $this->related(2001, 'Show', '/Show/Stagione 1');

        $result = $this->suggest();
        self::assertSame(['continue', '/Show/Stagione 1', 12, '12', 'no_downloads'], $this->summary($result)[0]);
        self::assertNull($result['first_episode']);
        self::assertNull($result['provider_name']);

        // Downloaded from episode 5 of a numbering that restarts at 1, or not? The user decides
        $this->series = [$this->own('5', 'Show2_Ep_05_SUB_ITA.mp4')];
        $summary = $this->summary($this->suggest());
        self::assertSame(['continue', '/Show/Stagione 1', 12, '12', 'first_episode'], $summary[0]);
        self::assertSame(['new_season', '/Show/Stagione 2', 0, null, 'first_episode'], $summary[1], 'a new season starts at 1 too');
    }

    public function testTheAnimesOwnEpisodesNeverRaiseTheOffset(): void
    {
        // After "Apply": part 2 is in "Stagione 1" with +12, its files next to part 1's
        $this->folders('/Kusuriya/Stagione 1');
        $this->others = [$this->record(2001, '12', '/Kusuriya/Stagione 1')];
        $this->own = new SeasonFolder()->setId(self::ID)->setTracker('myanimelist')->setFolder('/Kusuriya/Stagione 1')->setEpisodeOffset(12);
        $this->series = [
            $this->own('1', 'Kusuriya2_Ep_01_SUB_ITA.mp4', '/Kusuriya/Stagione 1', 'Kusuriya2_Ep_13_SUB_ITA.mp4')->setEpisodes([13]),
            $this->own('2', 'Kusuriya2_Ep_02_SUB_ITA.mp4', '/Kusuriya/Stagione 1', 'Kusuriya2_Ep_14_SUB_ITA.mp4')->setEpisodes([14]),
        ];
        $this->writeFile('/Kusuriya/Stagione 1', 'Kusuriya2_Ep_13_SUB_ITA.mp4');
        $this->writeFile('/Kusuriya/Stagione 1', 'Kusuriya2_Ep_14_SUB_ITA.mp4');

        $result = $this->suggest();

        self::assertSame('current', $result['series_folders'][0]['source']);
        self::assertSame(['continue', '/Kusuriya/Stagione 1', 12, '12', null], $this->summary($result)[0], 'the same offset as before: never +14');
    }

    public function testTheFileNameGivesTheSeriesAndTheSeason(): void
    {
        // Kuro Maid 3, with seasons 1 and 2 in "Stagione 1" put there by hand (no record, no association)
        $this->folders('/ShinigamiBocchanToKuroMaid/Stagione 1');
        $this->writeFile('/ShinigamiBocchanToKuroMaid/Stagione 1', 'ShinigamiBocchanToKuroMaid2_Ep_24_SUB_ITA.mp4');
        $this->series = [$this->own('1', 'ShinigamiBocchanToKuroMaid3_Ep_01_SUB_ITA.mp4')];

        $result = $this->suggest();

        self::assertSame([['folder' => '/ShinigamiBocchanToKuroMaid', 'source' => 'file_name', 'exists' => true, 'anime' => null]], $result['series_folders']);
        self::assertSame([
            ['continue', '/ShinigamiBocchanToKuroMaid/Stagione 1', 24, '24', null],
            ['new_season', '/ShinigamiBocchanToKuroMaid/Stagione 3', 0, null, null],
        ], $this->summary($result));
    }

    public function testAResolutionAfterTheEpisodeOfAFileIsNoRange(): void
    {
        $this->folders('/Show/Stagione 1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_12-1080p.mp4');
        $this->series = [$this->own('1', 'Show2_Ep_01_SUB_ITA.mp4')];

        self::assertContains(['continue', '/Show/Stagione 1', 12, '12', null], $this->summary($this->suggest()));
    }

    public function testTrailingDigitsOfATitleAreNoSeasonWithoutSuchASeries(): void
    {
        $this->series = [$this->own('1', 'MobPsycho100_Ep_01_SUB_ITA.mp4')];

        self::assertSame([['new_series', '/MobPsycho100/Stagione 1', 0, null, null]], $this->summary($this->suggest()));
    }

    public function testTheShortestTrailingDigitsAreTheSeason(): void
    {
        $this->folders('/MobPsycho100/Stagione 1', '/MobPsycho100/Stagione 2');
        $this->series = [$this->own('1', 'MobPsycho1003_Ep_01_SUB_ITA.mp4')];

        $result = $this->suggest();

        self::assertSame('/MobPsycho100', $result['series_folders'][0]['folder']);
        self::assertSame([
            ['existing', '/MobPsycho100/Stagione 2', 0, null, null],
            ['existing', '/MobPsycho100/Stagione 1', 0, null, null],
            ['new_season', '/MobPsycho100/Stagione 3', 0, null, null],
        ], $this->summary($result));
    }

    public function testOvasSpecialsAndMoviesGoToStagioneZero(): void
    {
        $this->folders('/Show/Stagione 1');
        $this->series = [$this->own('1', 'Show_OVA_01_SUB_ITA.mp4')];
        self::assertContains(['new_season', '/Show/Stagione 0', 0, null, null], $this->summary($this->suggest()));

        // A movie of the tracker, whatever its file name says
        $this->series = [$this->own('1', 'Show_Ep_01_SUB_ITA.mp4')];
        $this->listed = new ListAnime()->setId(self::ID)->setTracker('myanimelist')->setTitle('Show Movie')->setMediaType(ListAnimeType::movie);
        self::assertContains(['new_season', '/Show/Stagione 0', 0, null, null], $this->summary($this->suggest()));
    }

    public function testAnUnreachableLibrarySuggestsNothing(): void
    {
        $this->series = [$this->own('1', 'Show_Ep_01_SUB_ITA.mp4')];

        $result = $this->suggest(libraryDir: $this->libraryDir . '/not-mounted');

        self::assertStringContainsString('is the disk mounted?', $result['unreachable']);
        self::assertSame([], $result['suggestions']);
        self::assertSame([], $result['series_folders']);
    }

    public function testATrackerErrorKeepsTheFileNameSuggestions(): void
    {
        $this->folders('/Show/Stagione 1');
        $this->chainError = 'MyAnimeList answered 503.';
        $this->series = [$this->own('1', 'Show2_Ep_01_SUB_ITA.mp4')];

        $result = $this->suggest();

        self::assertSame('MyAnimeList answered 503.', $result['tracker_error']);
        self::assertSame([
            ['existing', '/Show/Stagione 1', 0, null, null],
            ['new_season', '/Show/Stagione 2', 0, null, null],
        ], $this->summary($result));
    }

    public function testTheSameFolderIsSuggestedOnce(): void
    {
        // The own and the related season folders are in the same series, which the file name names too
        $this->folders('/Show/Stagione 1', '/Show/Stagione 2');
        $this->own = new SeasonFolder()->setId(self::ID)->setTracker('myanimelist')->setFolder('/Show/Stagione 2')->setEpisodeOffset(0);
        $this->related(2001, 'Show', '/Show/Stagione 1');
        $this->series = [$this->own('1', 'Show2_Ep_01_SUB_ITA.mp4', '/Show/Stagione 2')];
        $this->writeFile('/Show/Stagione 2', 'Show2_Ep_01_SUB_ITA.mp4');

        $result = $this->suggest();

        self::assertSame([['/Show', 'current']], array_map(fn(array $s) => [$s['folder'], $s['source']], $result['series_folders']));
        $folders = array_column($result['suggestions'], 'folder');
        self::assertSame(array_values(array_unique($folders)), $folders);
        // "Show2" is season 2, which exists: no new season folder
        self::assertSame(['/Show/Stagione 2', '/Show/Stagione 1'], $folders);
    }

    public function testANameWithoutNumberIsTheFirstSeasonOfItsSeries(): void
    {
        // Season 2 was downloaded first; the provider names season 1 without a number
        $this->folders('/Show/Stagione 2');
        $this->others = [$this->record(2002, '12', '/Show/Stagione 2')];
        $this->series = [$this->own('1', 'Show_Ep_01_SUB_ITA.mp4')];

        self::assertSame([
            ['continue', '/Show/Stagione 2', 12, '12', null],
            ['new_season', '/Show/Stagione 1', 0, null, null],
        ], $this->summary($this->suggest()));
    }

    public function testCaseIsIgnoredWhenNoFolderHasTheExactName(): void
    {
        $this->folders('/KuroMaid/Stagione 1');
        $this->series = [$this->own('1', 'Kuromaid3_Ep_01_SUB_ITA.mp4')];

        $result = $this->suggest();

        self::assertSame('/KuroMaid', $result['series_folders'][0]['folder']);
        self::assertContains(['new_season', '/KuroMaid/Stagione 3', 0, null, null], $this->summary($result));
    }

    public function testZeroAndYearsAreNoSeasonNumbers(): void
    {
        $this->folders('/SteinsGate/Stagione 1', '/Show/Stagione 1');

        $this->series = [$this->own('1', 'SteinsGate0_Ep_01_SUB_ITA.mp4')];
        self::assertSame([['new_series', '/SteinsGate0/Stagione 1', 0, null, null]], $this->summary($this->suggest()));

        $this->series = [$this->own('1', 'Show2024_Ep_01_SUB_ITA.mp4')];
        self::assertSame([['new_series', '/Show2024/Stagione 1', 0, null, null]], $this->summary($this->suggest()));
    }

    public function testASeriesFolderOfAnEarlierPartWithAnotherNameTakesTheLastDigit(): void
    {
        // Seasons 1, 2 and 4 are there: season 3 goes in between, not after the highest
        $this->folders('/Dr. Stone/Stagione 1', '/Dr. Stone/Stagione 2', '/Dr. Stone/Stagione 4');
        $this->related(2002, 'Dr. Stone: Stone Wars', '/Dr. Stone/Stagione 2');
        $this->series = [$this->own('1', 'DrStone3_Ep_01_SUB_ITA.mp4')];

        $summary = $this->summary($this->suggest());

        self::assertContains(['new_season', '/Dr. Stone/Stagione 3', 0, null, null], $summary);
        self::assertNotContains(['new_season', '/Dr. Stone/Stagione 5', 0, null, null], $summary);
    }

    public function testEpisodesThatAreNotNumbersMakeTheOffsetAGuess(): void
    {
        $this->folders('/Show/Stagione 1');
        $this->others = [$this->record(2001, '12', '/Show/Stagione 1')];
        $this->related(2001, 'Show', '/Show/Stagione 1');
        $this->series = [$this->own('Special', 'Show_Special_SUB_ITA.mp4')];

        $result = $this->suggest();

        self::assertNull($result['first_episode']);
        self::assertSame(['continue', '/Show/Stagione 1', 12, '12', 'no_episode_number'], $this->summary($result)[0]);
    }

    public function testEverySeasonFolderGetsItsSuggestion(): void
    {
        $this->folders(...array_map(static fn(int $n) => '/Long/Stagione ' . $n, range(0, 14)));
        $this->series = [$this->own('1', 'Long_OVA_01_SUB_ITA.mp4')];

        $folders = array_column($this->suggest()['suggestions'], 'folder');

        self::assertCount(15, $folders);
        self::assertSame('/Long/Stagione 14', $folders[0]);
        self::assertSame('/Long/Stagione 0', $folders[14], 'the OVA has its button in Stagione 0');
    }

    public function testAFileOfTheAnimeMovedByHandIsStillItsOwn(): void
    {
        // The record still points to the temp folder
        $this->folders('/Show/Stagione 1');
        $this->series = [$this->own('1', 'Show_Ep_01_SUB_ITA.mp4')];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4');

        self::assertSame(['existing', '/Show/Stagione 1', 0, null, null], $this->summary($this->suggest())[0]);
    }

    /**
     * @param ?string $libraryDir another library folder (e.g. one that does not exist)
     */
    private function suggest(?string $libraryDir = null): array
    {
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $downloads->method('findSeriesDownloads')->willReturnCallback(fn() => $this->series);
        $downloads->method('findByFolder')->willReturnCallback(fn(Library $library, string $folder) => array_values(array_filter(
            [...$this->series, ...$this->others],
            static fn(EpisodeDownload $d) => $d->getLibrary() === $library && $d->getFolder() === $folder,
        )));

        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findFresh')->willReturnCallback(fn() => $this->own);
        $seasons->method('findBy')->willReturnCallback(fn(array $criteria) => array_values(array_filter(
            $this->associations,
            static fn(SeasonFolder $s) => $s->getTracker() === $criteria['tracker'] && in_array($s->getId(), $criteria['id'], true),
        )));

        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findOneBy')->willReturnCallback(fn() => $this->listed);

        $resolver = $this->createStub(SeasonOneResolver::class);
        $resolver->method('chain')->willReturnCallback(fn() => [$this->chain, $this->chainError]);

        $roots = new LibraryRoots($libraryDir ?? $this->libraryDir, $this->filmDir);
        $scanner = new LibraryScanner($roots, self::TEMP);
        $calculator = new EpisodeNumberCalculator();

        return new SeasonFolderSuggester($downloads, $seasons, $list, $resolver, new FolderEpisodeNumbers($downloads, $scanner, $calculator),
            $calculator, $scanner, $roots, self::TEMP)->suggest('myanimelist', self::ID);
    }

    /**
     * The suggestions as [kind, folder, offset, after_episode, confirm]
     *
     * @return list<array{0: string, 1: string, 2: int, 3: ?string, 4: ?string}>
     */
    private function summary(array $result): array
    {
        return array_map(static fn(array $s) => [$s['kind'], $s['folder'], $s['offset'], $s['after_episode'], $s['confirm']], $result['suggestions']);
    }

    private function folders(string ...$folders): void
    {
        new Filesystem()->mkdir(array_map(fn(string $folder) => $this->libraryDir . $folder, $folders));
    }

    /**
     * A download of another anime (record only, no file on disk)
     */
    private function record(int $malId, string $episode, string $folder): EpisodeDownload
    {
        return $this->storedDownload($malId, $episode, EpisodeDownloadState::completed, folder: $folder, file: sprintf('Other%d_Ep_%s_SUB_ITA.mp4', $malId, $episode));
    }

    /**
     * A download of the anime, in the temp folder unless told otherwise
     */
    private function own(string $episode, string $originalFile, string $folder = self::TEMP, ?string $file = null): EpisodeDownload
    {
        return $this->storedDownload(self::ID, $episode, EpisodeDownloadState::completed, folder: $folder, file: $originalFile)
            ->setFile($file ?? $originalFile);
    }

    /**
     * An earlier part of the series on the tracker, with its season folder
     */
    private function related(int $id, string $title, string $folder, ?string $startDate = null): void
    {
        $this->chain[self::ID] ??= new TrackerAnimeNode(self::ID, 'This anime', 'tv', null, 'https://myanimelist.net/anime/' . self::ID);
        $this->chain[$id] = new TrackerAnimeNode($id, $title, 'tv', $startDate, 'https://myanimelist.net/anime/' . $id);
        $this->associations[] = new SeasonFolder()->setId($id)->setTracker('myanimelist')->setFolder($folder)->setEpisodeOffset(0);
    }
}
