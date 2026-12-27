<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\LockFactory;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeRelease;
use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeFolderResolver;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\AutomaticDownloadFilter;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Provider\AnimeProviderInterface;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Download creation, duplicates, provider rule, republications, retries and provider switch (plan D9–D11, D21, D24).
 */
class EpisodeDownloadManagerTest extends AnimeDownloadTestCase
{
    private const int MAL_ID = 4242;
    private const int ANILIST_ID = 777;

    /** @var list<EpisodeDownload> */
    private array $series = [];
    private ?SeasonFolder $season = null;
    private ?AnimeProviderInterface $provider = null;
    /** @var list<string> page URLs already in anime_episode_release */
    private array $released = [];
    private string $mainProvider = 'animeworld';
    /** @var array<int, EpisodeDownload> the download that gives the provider of a series, by MyAnimeList id */
    private array $latestAccepted = [];
    /** @var list<int> MyAnimeList ids that are not in the cached list */
    private array $notListed = [];
    /** @var list<string> trackers whose cached list has every anime */
    private array $listedOn = ['myanimelist'];
    /** Status of every anime in the cached lists */
    private ListAnimeStatus $listStatus = ListAnimeStatus::watching;
    private string $mainTracker = 'myanimelist';

    protected function setUp(): void
    {
        parent::setUp();
        $this->series = [];
        $this->season = new SeasonFolder()->setId(self::MAL_ID)->setTracker('myanimelist')->setFolder('/Show/Stagione 1')->setEpisodeOffset(0);
        $this->released = [];
    }

    public function testNewEpisodeIsCreatedAndQueued(): void
    {
        $results = $this->process([$this->scraped('3')]);

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        $download = $results[0]->getDownload();
        self::assertSame(EpisodeDownloadState::created, $download->getState());
        self::assertSame('/Show/Stagione 1', $download->getFolder());
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $download->getFile());
        self::assertNotNull($download->getAcceptedAt());
        self::assertTrue($download->getTriggerTracker()->isTrigger());
        self::assertSame([['attemptId' => $download->getLastAttempt()->getId(), 'delayMs' => null]], $this->dispatched);
    }

    public function testRequestDelayIsApplied(): void
    {
        $this->process([$this->scraped('3')], delay: 60);

        self::assertSame(60000, $this->dispatched[0]['delayMs']);
    }

    public function testEpisodeWithoutLinkWaitsForAnAutomaticRetry(): void
    {
        $results = $this->process([$this->scraped('3', link: false)]);

        self::assertSame(EpisodeDownloadOutcome::waiting_link, $results[0]->getOutcome());
        $download = $results[0]->getDownload();
        self::assertSame(EpisodeDownloadState::error_starting, $download->getState());
        self::assertNull($download->getFile());
        self::assertSame('/Show/Stagione 1', $download->getFolder());
        self::assertCount(2, $download->getAttempts());
        self::assertSame('Node extraction service returned an empty URL', $download->getAttempts()->first()->getErrorMessage());
        self::assertSame(1, $download->getLastAttempt()->getRetryIndex());
        self::assertNotNull($download->getLastAttempt()->getScheduledAt());
        self::assertSame([['attemptId' => $download->getLastAttempt()->getId(), 'delayMs' => 3600 * 1000]], $this->dispatched);
    }

    public function testSeriesFollowsTheProviderOfItsLatestAcceptedDownload(): void
    {
        $this->series = [$this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, provider: 'animeworld')];

        $results = $this->process([$this->scraped('2', provider: 'animeunity')]);

        self::assertSame(EpisodeDownloadOutcome::rejected_provider, $results[0]->getOutcome());
        $rejected = $results[0]->getDownload();
        self::assertSame(EpisodeDownloadState::rejected_provider, $rejected->getState());
        self::assertNull($rejected->getFolder());
        self::assertNull($rejected->getFile());
        self::assertNull($rejected->getAcceptedAt());
        self::assertStringContainsString('follows animeworld', $rejected->getLastAttempt()->getErrorMessage());
        self::assertSame([], $this->dispatched);
    }

    public function testDownloadsRecordedBeforeAcceptanceTimesCountFromTheirCreation(): void
    {
        // Recorded before the deploy: no acceptance time, only the creation time
        $old = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, provider: 'animeworld');
        $old->setAcceptedAt(null);
        new \ReflectionProperty(EpisodeDownload::class, 'created')->setValue($old, new \DateTimeImmutable('-1 month'));
        $this->series = [$old];

        $results = $this->process([$this->scraped('2', provider: 'animeunity', url: '/anime/1-show/2')]);

        self::assertSame(EpisodeDownloadOutcome::rejected_provider, $results[0]->getOutcome());
    }

    public function testADryRunDeletesNothing(): void
    {
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::error_downloading, episodeUrl: '/play/show.abc/old');
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part', 'half');

        $request = $this->request()->setSave(false);
        $this->manager(...$this->series)->processDownloadRequest($request, $this->provider([$this->scraped('3', url: '/play/show.abc/new')]));

        self::assertSame('half', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part'));
        self::assertSame([], $this->dispatched);
    }

    public function testAChoiceOfEpisodesKeepsOnlyThoseAndEachRowSaysItsPageEpisode(): void
    {
        // A provider that returns more than asked: the manager checks the choice again
        $request = $this->request()->setEpisodeUrls(['/play/show.abc/ep2']);
        $results = $this->manager()->processDownloadRequest($request, $this->provider([$this->scraped('1'), $this->scraped('2'), $this->scraped('3')]));

        self::assertCount(1, $results);
        self::assertSame('/play/show.abc/ep2', $results[0]->getEpisodeUrl());
        self::assertSame('2', $results[0]->getProviderEpisode());
        self::assertSame('Show_Ep_02_SUB_ITA.mp4', $results[0]->getDownload()->getFile());
    }

    public function testAPreviewSavesAndQueuesNothing(): void
    {
        $request = $this->request()->setSave(false);
        $results = $this->manager()->processDownloadRequest($request, $this->provider([$this->scraped('3')]));

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        self::assertSame(0, $this->flushes);
        self::assertSame([], $this->dispatched);
    }

    public function testARowSaysWhetherTheFileGoesToTheTempFolder(): void
    {
        self::assertFalse($this->process([$this->scraped('3')])[0]->hasNoSeasonFolder());

        $this->season = null;
        $result = $this->process([$this->scraped('4')])[0];
        self::assertTrue($result->hasNoSeasonFolder());
        self::assertSame('/0000-temp', $result->getDownload()->getFolder());

        // Without a trigger tracker no season folder can apply: nothing to say
        $page = new ScrapedEpisode()->setProvider('animeworld')->setEpisodeUrl('/play/show.abc/ep5')->setEpisodeNumber('5')
            ->setDownloadUrl('https://cdn.example/Show_Ep_05_SUB_ITA.mp4')->setFilename('Show_Ep_05_SUB_ITA.mp4');
        self::assertNull($this->process([$page])[0]->hasNoSeasonFolder());
    }

    public function testOnlyEpisodesThatGetAFileSayWhetherItGoesToTheTempFolder(): void
    {
        $this->season = null;
        $completed = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/ep1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4');
        $this->series = [$completed];

        $results = $this->process([$this->scraped('1'), $this->scraped('2')]);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[0]->getOutcome());
        self::assertNull($results[0]->hasNoSeasonFolder(), 'nothing is written: nothing to say');
        self::assertSame(EpisodeDownloadOutcome::created, $results[1]->getOutcome());
        self::assertTrue($results[1]->hasNoSeasonFolder());
    }

    public function testTheSeasonFolderIsLookedUpOncePerAnimeOfThePage(): void
    {
        $this->season = null;

        $this->process([$this->scraped('1'), $this->scraped('2'), $this->scraped('3')]);

        // One lookup per new download (its folder and file), plus one for the flag of the whole page
        self::assertSame(3 + 1, $this->seasonLookups);
    }

    public function testRetiredDownloadsBelongToTheEpisodeThatRetiredThem(): void
    {
        $failed = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::error_downloading, provider: 'animeworld');
        $switched = $this->storedDownload(self::MAL_ID, '5', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/5');
        $switched->setAcceptedAt(new \DateTime('+1 minute'));
        $this->series = [$failed, $switched];

        $results = $this->process([
            $this->scraped('1', provider: 'animeunity', url: '/anime/1-show/1', file: 'Show_Ep_01_ITA.mp4'),
            $this->scraped('2', provider: 'animeunity', url: '/anime/1-show/2', file: 'Show_Ep_02_ITA.mp4'),
        ]);

        self::assertSame([$failed], $results[0]->getRetired());
        self::assertSame([], $results[1]->getRetired(), 'the next episode does not inherit them');
    }

    public function testAPreviewThatRetiresADownloadDeletesAndSavesNothing(): void
    {
        $failed = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::error_downloading, provider: 'animeworld');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4.part', 'half');
        $switched = $this->storedDownload(self::MAL_ID, '5', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/5');
        $switched->setAcceptedAt(new \DateTime('+1 minute'));
        $this->series = [$failed, $switched];

        $request = $this->request()->setSave(false);
        $results = $this->manager(...$this->series)->processDownloadRequest($request, $this->provider([
            $this->scraped('1', provider: 'animeunity', url: '/anime/1-show/1', file: 'Show_Ep_01_ITA.mp4'),
        ]));

        self::assertSame([$failed], $results[0]->getRetired(), 'the preview says it would retire it');
        self::assertSame('half', $this->readFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4.part'));
        self::assertSame(0, $this->flushes);
        self::assertSame([], $this->dispatched);
    }

    public function testTheSameRefusedPageIsNotRecordedTwice(): void
    {
        $accepted = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, provider: 'animeworld');
        $refused = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::rejected_provider, provider: 'animeunity', episodeUrl: '/anime/1-show/2');
        $this->series = [$accepted, $refused];

        $results = $this->process([$this->scraped('2', provider: 'animeunity', url: '/anime/1-show/2')]);

        self::assertSame($refused, $results[0]->getDownload());
        self::assertSame([], $this->persistedDownloads());
    }

    /**
     * @return iterable<string, array{0: EpisodeDownloadState, 1: bool, 2: bool, 3: EpisodeDownloadOutcome, 4: bool}>
     */
    public static function existingEpisodeProvider(): iterable
    {
        // [existing state, same page URL, file on disk, expected outcome, queued again]
        yield 'queued, same page' => [EpisodeDownloadState::created, true, false, EpisodeDownloadOutcome::already_queued, false];
        yield 'queued, republished' => [EpisodeDownloadState::created, false, false, EpisodeDownloadOutcome::retried, true];
        yield 'downloaded, same page' => [EpisodeDownloadState::completed, true, true, EpisodeDownloadOutcome::already_downloaded, false];
        yield 'downloaded, republished' => [EpisodeDownloadState::completed, false, true, EpisodeDownloadOutcome::redownload, true];
        yield 'downloaded but file missing' => [EpisodeDownloadState::completed, true, false, EpisodeDownloadOutcome::retried, true];
        yield 'failed, same page' => [EpisodeDownloadState::error_downloading, true, false, EpisodeDownloadOutcome::retried, true];
        yield 'no link, republished' => [EpisodeDownloadState::error_starting, false, false, EpisodeDownloadOutcome::retried, true];
        yield 'interrupted' => [EpisodeDownloadState::downloading, true, false, EpisodeDownloadOutcome::retried, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('existingEpisodeProvider')]
    public function testSameEpisodeOfTheSameProviderReusesTheRecord(EpisodeDownloadState $state, bool $samePage, bool $onDisk, EpisodeDownloadOutcome $outcome, bool $queued): void
    {
        $existing = $this->storedDownload(self::MAL_ID, '3', $state, episodeUrl: '/play/show.abc/old');
        $this->series = [$existing];
        if ($onDisk) {
            $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');
        }

        // Provider episode number "03" is the same episode as "3"
        $results = $this->process([$this->scraped('03', url: $samePage ? '/play/show.abc/old' : '/play/show.abc/new')]);

        self::assertSame($outcome, $results[0]->getOutcome());
        self::assertSame($existing, $results[0]->getDownload());
        self::assertSame([], $this->persistedDownloads(), 'no new record');
        if ($queued) {
            self::assertSame(EpisodeDownloadState::created, $existing->getState());
            self::assertSame($existing->getLastAttempt()->getId(), $this->dispatched[0]['attemptId']);
            self::assertSame($samePage ? '/play/show.abc/old' : '/play/show.abc/new', $existing->getEpisodeUrl());
        } else {
            self::assertSame($state, $existing->getState());
            self::assertSame([], $this->dispatched);
        }
    }

    /**
     * A download marked as removed in the library check (its file is gone on purpose) is not downloaded again when
     * the same episode arrives again: only its page is refreshed, for a later "Redownload".
     */
    public function testARemovedEpisodeIsNotQueuedAgainButKeepsTheNewestPage(): void
    {
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/old');
        $existing->setRemovedAt(new \DateTime('-1 day'));
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part', 'old half');

        $results = $this->process([$this->scraped('3', url: '/play/show.abc/new')]);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[0]->getOutcome());
        self::assertStringContainsString('Marked as removed', (string) $results[0]->getMessage());
        self::assertSame(EpisodeDownloadState::completed, $existing->getState());
        self::assertNotNull($existing->getRemovedAt());
        self::assertSame('/play/show.abc/new', $existing->getEpisodeUrl());
        self::assertNull($this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part'), 'the pieces of the old page are discarded');
        self::assertSame([], $this->dispatched);
    }

    public function testAFailedRemovedEpisodeIsNotRetriedWhenItComesAgain(): void
    {
        // A redownload that failed: still marked
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::error_downloading, episodeUrl: '/play/show.abc/old');
        $existing->setRemovedAt(new \DateTime('-1 day'));
        $this->series = [$existing];

        $results = $this->process([$this->scraped('3', url: '/play/show.abc/new')]);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[0]->getOutcome());
        self::assertSame(EpisodeDownloadState::error_downloading, $existing->getState());
        self::assertSame('/play/show.abc/new', $existing->getEpisodeUrl());
        self::assertSame([], $this->dispatched);
    }

    public function testAStaleRemovedMarkFollowsTheNormalRules(): void
    {
        // Marked as removed, but its file is back on disk: a republication replaces it as usual
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/old');
        $existing->setRemovedAt(new \DateTime('-1 day'));
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        $results = $this->process([$this->scraped('3', url: '/play/show.abc/new')]);

        self::assertSame(EpisodeDownloadOutcome::redownload, $results[0]->getOutcome());
    }

    public function testARemovedEpisodeBeingDownloadedAgainFollowsTheNormalRules(): void
    {
        // "Redownload" queued it: the mark stays until the download completes
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::created);
        $existing->setRemovedAt(new \DateTime('-1 day'));
        $this->series = [$existing];

        $results = $this->process([$this->scraped('3', url: $existing->getEpisodeUrl())]);

        self::assertSame(EpisodeDownloadOutcome::already_queued, $results[0]->getOutcome());
    }

    public function testRepublicationDiscardsThePartialFilesOfTheOldPage(): void
    {
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::error_downloading, episodeUrl: '/play/show.abc/old');
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part', 'old half');

        $results = $this->process([$this->scraped('3', url: '/play/show.abc/new')]);

        self::assertSame(EpisodeDownloadOutcome::retried, $results[0]->getOutcome());
        self::assertNull($this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part'), 'never resumed into the new file');
    }

    public function testSamePageKeepsThePartialFile(): void
    {
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::error_downloading);
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part', 'half');

        $this->process([$this->scraped('3', url: $existing->getEpisodeUrl())]);

        self::assertSame('half', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part'));
    }

    public function testRestartedNumberingOnAnotherAnimePageIsAnotherEpisode(): void
    {
        // The provider split the series: page 5 of the second anime page is episode 17
        $partOne = $this->storedDownload(self::MAL_ID, '5', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/e5', file: 'Show_Ep_05_SUB_ITA.mp4');
        $this->series = [$partOne];

        $results = $this->process([$this->scraped('5', url: '/play/show-part-2.xyz/e5', file: 'Show_Ep_17_SUB_ITA.mp4')]);

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        self::assertSame('Show_Ep_17_SUB_ITA.mp4', $results[0]->getDownload()->getFile());
        self::assertSame(EpisodeDownloadState::completed, $partOne->getState());
    }

    public function testTheDubbedEpisodeOfTheSameAnimePageIsAnotherDownload(): void
    {
        // AnimeUnity has both on one anime page: the dub must not replace the subtitled file
        $subtitled = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/30');
        $this->series = [$subtitled];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        $results = $this->process([
            $this->scraped('3', provider: 'animeunity', url: '/anime/1-show/31', file: 'Show_Ep_03_ITA.mp4'),
            $this->scraped('3', provider: 'animeunity', url: '/anime/1-show/32'),
        ]);

        self::assertSame([EpisodeDownloadOutcome::created, EpisodeDownloadOutcome::redownload], array_map(fn($r) => $r->getOutcome(), $results));
        self::assertSame('Show_Ep_03_ITA.mp4', $results[0]->getDownload()->getFile());
        self::assertSame($subtitled, $results[1]->getDownload(), 'the subtitled episode published again');
    }

    /**
     * @return iterable<string, array{0: EpisodeDownloadState, 1: ?string, 2: ?string}>
     */
    public static function unknownFileNameProvider(): iterable
    {
        // [state and file name of the subtitled download, file name of the dubbed episode]; null: no link yet
        yield 'the download waits for its link' => [EpisodeDownloadState::error_starting, null, 'Show_Ep_03_ITA.mp4'];
        yield 'the other episode has no link yet' => [EpisodeDownloadState::completed, 'Show_Ep_03_SUB_ITA.mp4', null];
        yield 'neither has a link' => [EpisodeDownloadState::error_starting, null, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unknownFileNameProvider')]
    public function testTheDubbedEpisodeIsAnotherDownloadAlsoWithoutTheFileNames(EpisodeDownloadState $state, ?string $file, ?string $dubbedFile): void
    {
        $subtitled = $this->storedDownload(self::MAL_ID, '3', $state, provider: 'animeunity', episodeUrl: '/anime/1-show/30');
        $subtitled->setOriginalFile($file)->setFile($file);
        $this->series = [$subtitled];
        if ($file !== null) {
            $this->writeFile('/Show/Stagione 1', $file);
        }

        $results = $this->process([
            $this->scraped('3', provider: 'animeunity', url: '/anime/1-show/31', file: $dubbedFile, link: $dubbedFile !== null)
                ->setOtherLanguageUrls(['/anime/1-show/30']),
        ]);

        self::assertSame($dubbedFile !== null ? EpisodeDownloadOutcome::created : EpisodeDownloadOutcome::waiting_link, $results[0]->getOutcome());
        self::assertNotSame($subtitled, $results[0]->getDownload());
        self::assertSame([$state, '/anime/1-show/30', $file], [$subtitled->getState(), $subtitled->getEpisodeUrl(), $subtitled->getFile()]);
    }

    public function testTheSamePageIsTheSameEpisodeWhateverItsFileNameSays(): void
    {
        // The site corrected the file name of the video
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/30', file: 'Show_Ep_03_ITA.mp4');
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_ITA.mp4');

        $results = $this->process([$this->scraped('3', provider: 'animeunity', url: '/anime/1-show/30', file: 'Show_Ep_03_SUB_ITA.mp4')]);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[0]->getOutcome());
        self::assertSame($existing, $results[0]->getDownload());
    }

    public function testSameFileOnAnotherAnimePageIsARepublication(): void
    {
        // The provider moved the anime to a new page and republished the episode there
        $existing = $this->storedDownload(self::MAL_ID, '11', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/e11');
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_11_SUB_ITA.mp4');

        $results = $this->process([$this->scraped('11', url: '/play/show.new/e11')]);

        self::assertSame(EpisodeDownloadOutcome::redownload, $results[0]->getOutcome());
        self::assertSame($existing, $results[0]->getDownload());
    }

    public function testRepublicationKeepsTheFileName(): void
    {
        // The republished file has another provider name: the download keeps its own (a reorganization renames it)
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::completed, episodeUrl: '/play/show.abc/old');
        $this->series = [$existing];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        $this->process([$this->scraped('3', url: '/play/show.abc/new', file: 'Show_Ep_03v2_SUB_ITA.mp4')]);

        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $existing->getFile());
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $existing->getOriginalFile());
    }

    public function testAfterASwitchEpisodesOfTheOldProviderAreNotDownloadedAgain(): void
    {
        // The series switched to animeunity (episode 2); animeunity returns every episode of its page
        $one = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, provider: 'animeworld');
        $two = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/2');
        $two->setAcceptedAt(new \DateTime('+1 minute'));
        $this->series = [$one, $two];
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_02_SUB_ITA.mp4');

        $results = $this->process([
            $this->scraped('1', provider: 'animeunity', url: '/anime/1-show/1'),
            $this->scraped('2', provider: 'animeunity', url: '/anime/1-show/2'),
        ]);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[0]->getOutcome());
        self::assertSame($one, $results[0]->getDownload());
        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[1]->getOutcome());
        self::assertSame([], $this->persistedDownloads());
        self::assertSame([], $this->dispatched);
    }

    public function testAfterASwitchAFailedEpisodeOfTheOldProviderGivesWay(): void
    {
        $failed = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::error_downloading, provider: 'animeworld');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4.part');
        $switched = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/2');
        $switched->setAcceptedAt(new \DateTime('+1 minute'));
        $this->series = [$failed, $switched];

        $results = $this->process([$this->scraped('1', provider: 'animeunity', url: '/anime/1-show/1', file: 'Show_Ep_01_ITA.mp4')]);

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        self::assertSame([$failed], $results[0]->getRetired(), 'the row says which download it retired');
        self::assertSame(EpisodeDownloadState::rejected_provider, $failed->getState(), 'its pending retry becomes stale');
        self::assertNull($this->readFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4.part'));
        self::assertNull($failed->getFolder(), 'a refused download takes no part in file operations');
        self::assertNull($failed->getFile());
    }

    public function testAfterASwitchAFailedEpisodeWhoseFileIsOnDiskIsKept(): void
    {
        // A failed redownload of a completed episode still has its complete file
        $failed = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::error_downloading, provider: 'animeworld', attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::error_downloading]);
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_01_SUB_ITA.mp4');
        $switched = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/2');
        $switched->setAcceptedAt(new \DateTime('+1 minute'));
        $this->series = [$failed, $switched];

        $results = $this->process([$this->scraped('1', provider: 'animeunity', url: '/anime/1-show/1')]);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $results[0]->getOutcome());
        self::assertSame(EpisodeDownloadState::error_downloading, $failed->getState());
        self::assertSame([], $this->persistedDownloads());
    }

    public function testAfterASwitchTheRefusedRecordIsAccepted(): void
    {
        $old = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, provider: 'animeworld');
        $switched = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::completed, provider: 'animeunity', episodeUrl: '/anime/1-show/2');
        $switched->setAcceptedAt(new \DateTime('+1 minute'));
        $refused = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::rejected_provider, provider: 'animeunity', episodeUrl: '/anime/1-show/3');
        $refused->setFolder(null)->setFile(null);
        $this->series = [$old, $switched, $refused];

        $results = $this->process([$this->scraped('3', provider: 'animeunity', url: '/anime/1-show/3')]);

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        self::assertSame($refused, $results[0]->getDownload());
        self::assertSame(EpisodeDownloadState::created, $refused->getState());
        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $refused->getFile());
        self::assertSame([], $this->persistedDownloads(), 'one record per episode');
    }

    public function testTheSameCollisionIsNotRecordedTwice(): void
    {
        $owner = $this->storedDownload(9999, '3', EpisodeDownloadState::completed);
        $first = $this->process([$this->scraped('3')], fileOwners: [$owner]);
        $this->series = [$first[0]->getDownload()];

        $second = $this->process([$this->scraped('3')], fileOwners: [$owner]);

        self::assertSame(EpisodeDownloadOutcome::rejected_collision, $second[0]->getOutcome());
        self::assertSame($first[0]->getDownload(), $second[0]->getDownload());
        self::assertSame([], $this->persistedDownloads());
    }

    public function testRunningEpisodeIsLeftAlone(): void
    {
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::downloading);
        $existing->getLastAttempt()->setWorker('host:1');
        $this->series = [$existing];
        $this->holdDownloadLock($existing->getId());

        $results = $this->process([$this->scraped('3', url: '/play/show.abc/new')]);

        self::assertSame(EpisodeDownloadOutcome::in_progress, $results[0]->getOutcome());
        self::assertSame(EpisodeDownloadState::downloading, $existing->getState());
        self::assertSame([], $this->dispatched);
    }

    public function testRunStartedBeforeTheDownloadLockCountsAsRunningForHalfAnHour(): void
    {
        // Started by a worker older than the lock (no worker recorded) 10 minutes ago: treated as running
        $existing = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::downloading);
        $existing->getLastAttempt()->setStarted(new \DateTime('-10 minutes'));
        $this->series = [$existing];

        $results = $this->process([$this->scraped('3')]);
        self::assertSame(EpisodeDownloadOutcome::in_progress, $results[0]->getOutcome());

        // 40 minutes ago: interrupted
        $existing->getLastAttempt()->setStarted(new \DateTime('-40 minutes'));
        $results = $this->process([$this->scraped('3')]);
        self::assertSame(EpisodeDownloadOutcome::retried, $results[0]->getOutcome());
    }

    public function testFileOfAnotherEpisodeIsACollision(): void
    {
        // Two associations share the folder: another download already owns the computed name
        $owner = $this->storedDownload(9999, '3', EpisodeDownloadState::completed);

        $results = $this->process([$this->scraped('3')], fileOwners: [$owner]);

        self::assertSame(EpisodeDownloadOutcome::rejected_collision, $results[0]->getOutcome());
        $download = $results[0]->getDownload();
        self::assertSame(EpisodeDownloadState::rejected_collision, $download->getState());
        self::assertNull($download->getFile());
        self::assertStringContainsString('belongs to download #' . $owner->getId(), $results[0]->getMessage());
        self::assertSame([], $this->dispatched);
    }

    public function testCollisionsCompareNamesByteForByte(): void
    {
        // The database collation would match "show_ep_03…", the filesystem would not
        $other = $this->storedDownload(9999, '3', EpisodeDownloadState::completed, file: 'show_ep_03_SUB_ITA.mp4');
        $repository = $this->createPartialMock(EpisodeDownloadRepository::class, ['findBy']);
        $repository->expects($this->once())->method('findBy')->willReturn([$other]);

        $owners = $repository->findByFolderAndFile(Library::series, '/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        self::assertSame([], $owners);
    }

    public function testTwoEpisodesOfOneRequestCannotTakeTheSameName(): void
    {
        $results = $this->process([
            $this->scraped('3', file: 'Show_Ep_03_SUB_ITA.mp4'),
            $this->scraped('4', file: 'Show_Ep_03_SUB_ITA.mp4'),
        ]);

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        self::assertSame(EpisodeDownloadOutcome::rejected_collision, $results[1]->getOutcome());
    }

    public function testSeasonOffsetIsAppliedToNewDownloads(): void
    {
        $this->season->setEpisodeOffset(12);

        $results = $this->process([$this->scraped('3')]);

        self::assertSame('15', $results[0]->getDownload()->getEpisode());
        self::assertSame('Show_Ep_15_SUB_ITA.mp4', $results[0]->getDownload()->getFile());
    }

    public function testWebRequestFailsWhenTheLibraryIsBusy(): void
    {
        $this->holdGuard();

        $this->expectException(AnimeLibraryBusyException::class);
        $this->manager()->processDownloadRequest($this->request(), $this->provider([$this->scraped('3')]), wait: false);
    }

    public function testRetryOfACompletedDownloadReplacesTheFile(): void
    {
        $download = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::completed);
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        $result = $this->manager($download)->retryDownload($download);

        self::assertSame(EpisodeDownloadOutcome::redownload, $result->getOutcome());
        self::assertSame(EpisodeDownloadState::created, $download->getState());
        self::assertCount(2, $download->getAttempts());
        self::assertSame(0, $download->getLastAttempt()->getRetryIndex());
        self::assertSame('video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'), 'the file is kept until the new one is complete');
        self::assertSame($download->getLastAttempt()->getId(), $this->dispatched[0]['attemptId']);
    }

    public function testRetryIsRefusedWhileRunning(): void
    {
        $download = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::downloading);
        $download->getLastAttempt()->setWorker('host:1');
        $this->holdDownloadLock($download->getId());

        $this->expectException(DownloadActionException::class);
        $this->expectExceptionMessage('being downloaded right now');
        $this->manager($download)->retryDownload($download);
    }

    public function testRetryIsRefusedForRejectedDownloads(): void
    {
        $download = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::rejected_provider);

        $this->expectException(DownloadActionException::class);
        $this->expectExceptionMessage('Switch provider');
        $this->manager($download)->retryDownload($download);
    }

    public function testRetryOfAnInterruptedDownloadWhoseFileFinishedRecordsIt(): void
    {
        $download = $this->storedDownload(self::MAL_ID, '3', EpisodeDownloadState::downloading);
        $download->getLastAttempt()->setWorker('host:1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        $result = $this->manager($download)->retryDownload($download);

        self::assertSame(EpisodeDownloadOutcome::already_downloaded, $result->getOutcome());
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
        self::assertSame([], $this->dispatched);
    }

    public function testSwitchProviderAcceptsTheRefusedDownload(): void
    {
        $old = $this->storedDownload(self::MAL_ID, '1', EpisodeDownloadState::completed, provider: 'animeworld');
        $refused = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::rejected_provider, provider: 'animeunity', folder: null, file: 'Show_Ep_02_SUB_ITA.mp4');
        $refused->setFolder(null)->setFile(null);
        $this->series = [$old, $refused];

        $result = $this->manager($refused)->switchProvider($refused);

        self::assertSame(EpisodeDownloadOutcome::created, $result->getOutcome());
        self::assertSame(EpisodeDownloadState::created, $refused->getState());
        self::assertSame('/Show/Stagione 1', $refused->getFolder());
        self::assertSame('Show_Ep_02_SUB_ITA.mp4', $refused->getFile());
        self::assertNotNull($refused->getAcceptedAt());
        self::assertSame($refused->getLastAttempt()->getId(), $this->dispatched[0]['attemptId']);

        // From now on the series follows animeunity: a new animeworld episode is refused
        $this->series = [$old, $refused];
        $results = $this->process([$this->scraped('3', provider: 'animeworld')]);
        self::assertSame(EpisodeDownloadOutcome::rejected_provider, $results[0]->getOutcome());
    }

    public function testSwitchProviderRetiresAFailedDownloadOfTheOldProvider(): void
    {
        $failed = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::error_downloading, provider: 'animeworld');
        $this->addStoredAttempt($failed, EpisodeDownloadState::created, retryIndex: 1);
        $refused = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::rejected_provider, provider: 'animeunity', file: 'Show_Ep_02_ITA.mp4');
        $refused->setFolder(null)->setFile(null);
        $this->series = [$failed, $refused];

        $result = $this->manager($refused)->switchProvider($refused);

        self::assertSame([$failed], $result->getRetired(), 'the switch says what it retired');
        self::assertSame(EpisodeDownloadState::rejected_provider, $failed->getState());
        self::assertSame(EpisodeDownloadState::rejected_provider, $failed->getLastAttempt()->getState(), 'the scheduled retry is no longer the latest attempt');
        self::assertSame(EpisodeDownloadState::created, $refused->getState());
    }

    public function testSwitchProviderIsRefusedWhenTheEpisodeExistsWithTheOtherProvider(): void
    {
        $old = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::completed, provider: 'animeworld');
        $refused = $this->storedDownload(self::MAL_ID, '2', EpisodeDownloadState::rejected_provider, provider: 'animeunity');
        $this->series = [$old, $refused];

        $this->expectException(DownloadActionException::class);
        $this->expectExceptionMessage('already downloaded with animeworld');
        $this->manager($refused)->switchProvider($refused);
    }

    public function testCheckNewEpisodesWaitsForAPendingRecovery(): void
    {
        $operations = $this->createStub(SeasonFolderOperationRepository::class);
        $pending = new SeasonFolderOperation(ReorganizationKind::edit, 'myanimelist', 1, 'x');
        $this->setId($pending, 5);
        $operations->method('findPending')->willReturn($pending);
        $this->guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)), $operations);
        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('fetchLatestEpisodeUrls')->willThrowException(new \LogicException('The home must not be read'));
        $this->provider = $provider;

        self::assertSame([], $this->manager()->checkNewEpisodes('animeworld'));
    }

    public function testCheckNewEpisodesRecordsHandledPagesOnly(): void
    {
        $running = $this->storedDownload(self::MAL_ID, '5', EpisodeDownloadState::downloading);
        $running->getLastAttempt()->setWorker('host:1');
        $this->holdDownloadLock($running->getId());
        $this->series = [$running];

        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('getWebsiteUrl')->willReturn('https://www.animeworld.ac');
        $provider->method('fetchLatestEpisodeUrls')->willReturn(['/play/show.abc/new4', '/play/show.abc/new5', '/play/broken.abc/1', '/play/show.abc/old']);
        $provider->method('scrapeEpisodes')->willReturnCallback(function (EpisodeDownloadRequest $request): array {
            return match ($request->getUrlPath()) {
                '/play/show.abc/new4' => [$this->scraped('4', url: '/play/show.abc/new4')],
                '/play/show.abc/new5' => [$this->scraped('5', url: '/play/show.abc/new5')],
                '/play/broken.abc/1' => throw new SiteUnavailableException('down'),
            };
        });
        $this->provider = $provider;
        $this->released = ['/play/show.abc/old'];

        $results = $this->manager()->checkNewEpisodes('animeworld');

        self::assertSame([EpisodeDownloadOutcome::created, EpisodeDownloadOutcome::in_progress], array_map(fn($r) => $r->getOutcome(), $results));
        // The running episode and the unreachable page come back at the next run
        self::assertSame(['/play/show.abc/new4'], $this->releases());
    }

    public function testACheckOfAnotherProviderOnlyHandlesTheSeriesThatFollowIt(): void
    {
        $anime = ['/anime/1-followed/10' => self::MAL_ID, '/anime/2-of-the-main-provider/20' => 2, '/anime/3-without-downloads/30' => 3, '/anime/4-not-in-the-lists/40' => 4];
        $this->notListed = [4];
        $this->latestAccepted = [
            self::MAL_ID => new EpisodeDownload()->setProvider('animeunity'),
            2 => new EpisodeDownload()->setProvider('animeworld'),
        ];
        $pagesRead = [];
        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('getWebsiteUrl')->willReturn('https://animeunity.cv');
        $provider->method('fetchLatestEpisodeUrls')->willReturn(array_keys($anime));
        $provider->method('fetchTrackers')->willReturnCallback(static function (string $path) use ($anime, &$pagesRead): array {
            $pagesRead[] = $path;

            return [TrackerIdentifier::fromMyAnimeList($anime[$path])];
        });
        $provider->method('scrapeEpisodes')->willReturnCallback(fn(EpisodeDownloadRequest $request): array => [
            $this->scraped('3', provider: 'animeunity', url: $request->getUrlPath(), file: basename($request->getUrlPath()) . '.mp4')
                ->setTrackers([TrackerIdentifier::fromMyAnimeList($anime[$request->getUrlPath()])]),
        ]);
        $this->provider = $provider;
        $manager = $this->manager();

        $results = $manager->checkNewEpisodes('animeunity');

        self::assertSame([EpisodeDownloadOutcome::created], array_map(fn($r) => $r->getOutcome(), $results));
        self::assertSame(['/anime/1-followed/10'], array_map(fn(EpisodeDownload $d) => $d->getEpisodeUrl(), $this->persistedDownloads()), 'no refusal is recorded either');
        self::assertSame(['/anime/1-followed/10'], $this->releases());
        self::assertSame(array_keys($anime), $pagesRead);

        // The series switched to this provider: its episode is taken at the next run. The pages are not read again
        $this->released = $this->releases();
        $this->latestAccepted[2] = new EpisodeDownload()->setProvider('animeunity');
        $results = $manager->checkNewEpisodes('animeunity');

        self::assertSame(['/anime/2-of-the-main-provider/20'], array_map(fn($r) => $r->getDownload()->getEpisodeUrl(), $results));
        self::assertCount(count($anime), $pagesRead);
    }

    public function testTheMainProviderTakesASeriesWithoutDownloads(): void
    {
        $this->mainProvider = 'animeunity';
        $provider = $this->createMock(AnimeProviderInterface::class);
        $provider->method('getWebsiteUrl')->willReturn('https://animeunity.cv');
        $provider->method('fetchLatestEpisodeUrls')->willReturn(['/anime/3-without-downloads/30']);
        $provider->method('scrapeEpisodes')->willReturn([$this->scraped('1', provider: 'animeunity', url: '/anime/3-without-downloads/30')]);
        $provider->expects(self::never())->method('fetchTrackers');
        $this->provider = $provider;

        $results = $this->manager()->checkNewEpisodes('animeunity');

        self::assertSame([EpisodeDownloadOutcome::created], array_map(fn($r) => $r->getOutcome(), $results));
    }

    /**
     * @return list<string> the pages recorded in anime_episode_release
     */
    private function releases(): array
    {
        return array_map(static fn(EpisodeRelease $r) => $r->getEpisodeUrl(), array_values(array_filter($this->persisted, static fn($e) => $e instanceof EpisodeRelease)));
    }

    public function testAnAutomaticDownloadNeedsAStatusChosenInTheSettings(): void
    {
        $request = $this->request()->setFilter(true);

        $this->listStatus = ListAnimeStatus::plan_to_watch;
        $results = $this->manager()->processDownloadRequest($request, $this->provider([$this->scraped('3')]));
        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());

        $this->dispatched = [];
        $this->listStatus = ListAnimeStatus::dropped;
        try {
            $this->manager()->processDownloadRequest($request, $this->provider([$this->scraped('3')]));
            self::fail('Refused');
        } catch (AutomaticDownloadRefusedException $e) {
            self::assertStringContainsString('has the status "dropped"', $e->getMessage());
        }
        self::assertSame([[], []], [$this->persisted, $this->dispatched]);
    }

    public function testADownloadAddedByHandIsAcceptedWithAnyStatus(): void
    {
        $this->listStatus = ListAnimeStatus::dropped;

        $results = $this->manager()->processDownloadRequest($this->request()->setFilter(true)->setManual(true), $this->provider([$this->scraped('3')]));

        self::assertSame(EpisodeDownloadOutcome::created, $results[0]->getOutcome());
        self::assertCount(1, $this->dispatched);
    }

    public function testASeriesStartedFromTheAniListListStaysThereWhenMyAnimeListGetsIt(): void
    {
        $this->mainTracker = 'anilist';
        $this->season = new SeasonFolder()->setId(self::ANILIST_ID)->setTracker('anilist')->setFolder('/Show/Stagione 1')->setEpisodeOffset(0);
        $this->listedOn = ['anilist'];

        $first = $this->processOfBothTrackers('1')->getDownload();
        self::assertSame('anilist', $first->getTriggerTracker()->getTracker());
        self::assertSame('/Show/Stagione 1', $first->getFolder());

        $this->series = [$first];
        $this->listedOn = ['myanimelist', 'anilist'];

        $second = $this->processOfBothTrackers('2')->getDownload();
        self::assertSame('anilist', $second->getTriggerTracker()->getTracker());
        self::assertSame('/Show/Stagione 1', $second->getFolder());

        $again = $this->processOfBothTrackers('1');
        self::assertSame(EpisodeDownloadOutcome::already_queued, $again->getOutcome());
        self::assertSame($first, $again->getDownload());
    }

    public function testASeriesWithoutSeasonFolderStaysOnTheTrackerOfItsAcceptedDownloads(): void
    {
        $this->season = null;
        $this->listedOn = ['anilist'];
        $first = $this->processOfBothTrackers('1', manual: true)->getDownload();
        $this->series = [$first];
        $this->listedOn = ['myanimelist', 'anilist'];

        self::assertSame($first, $this->processOfBothTrackers('1', manual: true)->getDownload());

        // A refused download does not make a series: the first tracker of the page, as for a new one
        $first->setState(EpisodeDownloadState::rejected_collision);
        self::assertSame('myanimelist', $this->processOfBothTrackers('2', manual: true)->getDownload()->getTriggerTracker()->getTracker());
    }

    public function testANewSeriesInBothListsStartsFromTheFirstTrackerOfThePage(): void
    {
        $this->mainTracker = 'anilist';
        $this->season = null;
        $this->listedOn = ['myanimelist', 'anilist'];

        self::assertSame('myanimelist', $this->processOfBothTrackers('1')->getDownload()->getTriggerTracker()->getTracker());
    }

    public function testCheckNewEpisodesNeverReadsAgainThePageOfARefusedAnime(): void
    {
        $this->listStatus = ListAnimeStatus::completed;
        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('getWebsiteUrl')->willReturn('https://www.animeworld.ac');
        $provider->method('fetchLatestEpisodeUrls')->willReturn(['/play/show.abc/new4']);
        $provider->method('scrapeEpisodes')->willReturn([$this->scraped('4', url: '/play/show.abc/new4')]);
        $this->provider = $provider;

        self::assertSame([], $this->manager()->checkNewEpisodes('animeworld'));

        self::assertSame([], $this->dispatched);
        self::assertCount(1, $this->persisted);
        self::assertInstanceOf(EpisodeRelease::class, $this->persisted[0]);
    }

    /**
     * @param list<ScrapedEpisode> $scraped
     * @param list<EpisodeDownload> $fileOwners
     * @return list<EpisodeDownloadResult>
     */
    private function process(array $scraped, array $fileOwners = [], int $delay = 0): array
    {
        $this->dispatched = [];

        return $this->manager(...$this->series)->processDownloadRequest($this->request($delay), $this->provider($scraped, $fileOwners));
    }

    /**
     * One episode of a page with the id of both trackers, only for anime in the cached lists.
     */
    private function processOfBothTrackers(string $number, bool $manual = false): EpisodeDownloadResult
    {
        $episode = $this->scraped($number)->addTracker(TrackerIdentifier::fromAniList(self::ANILIST_ID));
        $request = $this->request()->setFilter(true)->setManual($manual);

        return $this->manager(...$this->series)->processDownloadRequest($request, $this->provider([$episode]))[0];
    }

    /**
     * @param list<ScrapedEpisode> $scraped
     * @param list<EpisodeDownload> $fileOwners
     */
    private function provider(array $scraped, array $fileOwners = []): AnimeProviderInterface
    {
        $this->fileOwners = $fileOwners;
        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('scrapeEpisodes')->willReturn($scraped);

        return $provider;
    }

    /** @var list<EpisodeDownload> */
    private array $fileOwners = [];

    /** Season folder reads (findFresh) */
    private int $seasonLookups = 0;

    private function manager(EpisodeDownload ...$known): EpisodeDownloadManager
    {
        $downloads = $this->createStub(EpisodeDownloadRepository::class);
        $ofSeries = fn(string $tracker): array => array_values(array_filter(
            $this->series,
            static fn(EpisodeDownload $d) => $d->getTriggerTracker()?->getTracker() === $tracker,
        ));
        $downloads->method('findSeriesDownloads')->willReturnCallback($ofSeries);
        $downloads->method('findLatestAccepted')->willReturnCallback(
            fn(string $tracker, int $id): ?EpisodeDownload => $this->latestAccepted[$id]
                ?? array_find($ofSeries($tracker), static fn(EpisodeDownload $d) => !$d->getState()->isRejected()),
        );
        $downloads->method('findByProviderAndEpisodeUrl')->willReturn([]);
        $downloads->method('findByFolderAndFile')->willReturnCallback(fn(Library $library, string $folder, string $file) => array_values(array_filter(
            [...$this->fileOwners, ...$this->series],
            static fn(EpisodeDownload $d) => $d->getFolder() === $folder && $d->getFile() === $file,
        )));

        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findFresh')->willReturnCallback(function (string $tracker) {
            $this->seasonLookups++;

            return $this->season?->getTracker() === $tracker ? $this->season : null;
        });

        $releases = $this->createStub(EpisodeReleaseRepository::class);
        $releases->method('findOneBy')->willReturnCallback(fn(array $criteria) => in_array($criteria['episodeUrl'], $this->released, true) ? new EpisodeRelease() : null);

        $providers = $this->provider !== null ? ['animeworld' => fn() => $this->provider, 'animeunity' => fn() => $this->provider] : [];

        // The cached lists (used by checkNewEpisodes(), which filters)
        $trackers = [];
        foreach (['myanimelist', 'anilist'] as $name) {
            $tracker = $this->createStub(AnimeTrackerInterface::class);
            $tracker->method('existsInAnimeCache')->willReturnCallback(fn(int $id): bool => in_array($name, $this->listedOn, true) && !in_array($id, $this->notListed, true));
            $trackers[$name] = static fn() => $tracker;
        }
        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findOneBy')->willReturn(new ListAnime()->setStatus($this->listStatus));
        $saved = $this->createStub(SavedAnimeSettingsRepository::class);
        $saved->method('get')->willReturn(new SavedAnimeSettings()->setMainTracker($this->mainTracker)->setMainProvider($this->mainProvider));
        $settings = new AnimeSettings(null, null, $saved);

        return new EpisodeDownloadManager(
            entityManager: $this->entityManager(...$known, ...$this->series),
            bus: $this->bus,
            providerLocator: new AnimeProviderLocator(new ServiceLocator($providers)),
            folderResolver: new AnimeFolderResolver($seasons, '/0000-temp'),
            trackerLocator: new AnimeTrackerLocator(new ServiceLocator($trackers)),
            episodeCalculator: new EpisodeNumberCalculator(),
            releaseRepository: $releases,
            downloadRepository: $downloads,
            animeStorage: $this->storage,
            guard: $this->guard,
            retryPolicy: new DownloadRetryPolicy(),
            settings: $settings,
            cache: new ArrayAdapter(),
            automaticFilter: new AutomaticDownloadFilter($settings, $list),
            logger: new NullLogger(),
        );
    }

    private function scraped(string $number, string $provider = 'animeworld', ?string $url = null, ?string $file = null, bool $link = true): ScrapedEpisode
    {
        $file ??= 'Show_Ep_' . str_pad(ltrim($number, '0') ?: '0', 2, '0', STR_PAD_LEFT) . '_SUB_ITA.mp4';
        $episode = new ScrapedEpisode()
            ->setProvider($provider)
            ->setEpisodeUrl($url ?? "/play/show.abc/ep$number")
            ->setEpisodeNumber($number)
            ->addTracker(TrackerIdentifier::fromMyAnimeList(self::MAL_ID));

        return $link
            ? $episode->setDownloadUrl('https://cdn.example/' . $file)->setFilename($file)
            : $episode->setLinkError('Node extraction service returned an empty URL');
    }

    private function request(int $delay = 0): EpisodeDownloadRequest
    {
        // filter=false: the first scraped tracker is the trigger (no list cache needed)
        return new EpisodeDownloadRequest()
            ->setUrl('https://www.animeworld.ac/play/show.abc/x')
            ->setFilter(false)
            ->setDelay($delay);
    }
}
