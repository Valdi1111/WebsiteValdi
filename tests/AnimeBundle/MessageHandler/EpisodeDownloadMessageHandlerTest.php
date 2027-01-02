<?php

namespace App\Tests\AnimeBundle\MessageHandler;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\DownloadCancelledException;
use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Message\EpisodeDownloadMessage;
use App\AnimeBundle\MessageHandler\EpisodeDownloadMessageHandler;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\EpisodeFileLink;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Repository\EpisodeDownloadAttemptRepository;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeFolderResolver;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\Downloader\EpisodeDownloaderInterface;
use App\AnimeBundle\Service\AutomaticDownloadFilter;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Provider\AnimeProviderInterface;
use App\AnimeBundle\Event\AnimeLibraryGuardReleasedEvent;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Service\Downloader\YtDlpProgressParser;
use App\AnimeBundle\Service\Live\AnimeTopics;
use App\AnimeBundle\Service\Live\DownloadEventPublisher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Worker: which attempts run, link renewal, results, automatic retries, interrupted runs and file replacement.
 */
class EpisodeDownloadMessageHandlerTest extends AnimeDownloadTestCase
{
    /** @var list<array{file: ?string, output: ?string, lockHeld: bool}> */
    private array $downloads = [];
    private ?\Throwable $downloadError = null;
    private EpisodeFileLink|\Throwable|null $link = null;
    private ?string $downloadContent = 'new video';
    /** Progress lines the fake yt-dlp reports */
    private array $progressLines = [];
    /** Live updates sent to the hub: [topic, data] */
    private array $live = [];
    private ?DownloadEventPublisher $events = null;
    private ?BufferingLogger $logger = null;
    /** What another process does while the fake yt-dlp runs */
    private ?\Closure $meanwhile = null;
    private bool $stopsWhenCancelled = true;

    public function testQueuedDownloadRuns(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadState::completed, $download->getState());
        self::assertSame(EpisodeDownloadState::completed, $download->getLastAttempt()->getState());
        self::assertNotNull($download->getLastAttempt()->getWorker());
        self::assertSame([['file' => 'Show_Ep_03_SUB_ITA.mp4', 'output' => null, 'lockHeld' => true]], $this->downloads);
        // The download lock is free again
        self::assertFalse($this->guard->run(fn() => $this->guard->isDownloadRunning($download->getId())));
        self::assertSame([], $this->dispatched);
    }

    public function testACompletedDownloadClearsTheRemovedMark(): void
    {
        // "Redownload" of a download marked as removed in the library check
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $download->setRemovedAt(new \DateTime('-1 day'));

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadState::completed, $download->getState());
        self::assertNull($download->getRemovedAt());
    }

    public function testPendingSeasonFolderOperationPostponesTheDownload(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $operations = $this->createStub(SeasonFolderOperationRepository::class);
        $pending = new SeasonFolderOperation(ReorganizationKind::edit, 'myanimelist', 7, 'x');
        $this->setId($pending, 77);
        $operations->method('findPending')->willReturn($pending);
        $this->guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)), $operations);

        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
        self::assertSame(EpisodeDownloadState::created, $download->getState());
        self::assertSame([['attemptId' => $download->getLastAttempt()->getId(), 'delayMs' => EpisodeDownloadMessageHandler::FINISH_RETRY_DELAY * 1000]], $this->dispatched);
    }

    public function testAMissingFilmsLibraryPostponesTheDownload(): void
    {
        // An interrupted download of the films library while there is none (or its folder is missing): its file cannot
        // be looked at, so the claim waits (a new download fails instead: yt-dlp refuses the missing folder)
        $download = $this->storedDownload(7, '1', EpisodeDownloadState::downloading, folder: '/Film (2022)', file: 'Film_Movie_SUB_ITA.mp4');
        $download->getLastAttempt()->setWorker('host:1');
        $download->setLibrary(Library::films);

        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
        self::assertSame(EpisodeDownloadState::downloading, $download->getState());
        self::assertSame([['attemptId' => $download->getLastAttempt()->getId(), 'delayMs' => EpisodeDownloadMessageHandler::FINISH_RETRY_DELAY * 1000]], $this->dispatched);
    }

    public function testStaleAttemptIsSkipped(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created, attemptStates: [EpisodeDownloadState::created, EpisodeDownloadState::created]);

        $this->handle($download, $download->getAttempts()->first());

        self::assertSame([], $this->downloads);
        self::assertSame(EpisodeDownloadState::created, $download->getState());
    }

    public function testAttemptThatAlreadyRanIsSkipped(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_downloading);

        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
    }

    public function testFailureSchedulesTheFirstAutomaticRetry(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->downloadError = new \RuntimeException('yt-dlp exited with 1');

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadState::error_downloading, $download->getState());
        $failed = $download->getAttempts()->first();
        self::assertSame('yt-dlp exited with 1', $failed->getErrorMessage());
        $retry = $download->getLastAttempt();
        self::assertNotSame($failed, $retry);
        self::assertSame(EpisodeDownloadState::created, $retry->getState());
        self::assertSame(1, $retry->getRetryIndex());
        self::assertSame([['attemptId' => $retry->getId(), 'delayMs' => 300 * 1000]], $this->dispatched);
    }

    public function testTheProgressIsPublishedAndTheStateChangesAtTheRelease(): void
    {
        $this->liveEvents();
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->progressLines = [
            '[download]  10.0% of ~ 350.00MiB at  2.00MiB/s ETA 02:30 (frag 8/80)',
            '[download]  11.0% of ~ 350.00MiB at  2.00MiB/s ETA 02:28 (frag 9/80)',
            '[download] 100% of  350.00MiB in 00:02:55 at 2.00MiB/s',
        ];

        $this->handle($download, $download->getLastAttempt());

        $progress = array_values(array_filter($this->live, static fn(array $u) => $u[1]['type'] === 'progress'));
        self::assertSame([10, 100], array_map(static fn(array $u) => $u[1]['percent'], $progress), 'at most once per second, the last line always');
        self::assertTrue($progress[0][1]['estimated']);
        self::assertSame(8, $progress[0][1]['fragment']);
        $changed = array_values(array_filter($this->live, static fn(array $u) => $u[1]['type'] === 'changed'));
        self::assertCount(2, $changed, 'claimed (downloading), then completed: each when the guard was released');
        self::assertSame([$download->getId()], $changed[0][1]['ids']);
        self::assertSame([], array_filter($this->live, static fn(array $u) => $u[0] === AnimeTopics::DOWNLOAD_FAILURES));
    }

    public function testOnlyTheFirstAndTheLastLineOfTheProgressAreLogged(): void
    {
        $this->logger = new BufferingLogger();
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->progressLines = [
            '[download]  10.0% of ~ 350.00MiB at  2.00MiB/s ETA 02:30 (frag 8/80)',
            '[download]  11.0% of ~ 350.00MiB at  2.00MiB/s ETA 02:28 (frag 9/80)',
            '[download] 100% of  350.00MiB in 00:02:55 at 2.00MiB/s',
        ];

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(
            [
                "Downloading #{$download->getId()}: 10.0% of ~350.00MiB at 2.00MiB/s, ETA 02:30 (frag 8/80)",
                "Downloading #{$download->getId()}: 100.0% of 350.00MiB at 2.00MiB/s in 00:02:55",
                'Downloaded episode successfully',
            ],
            array_column($this->logger->cleanLogs(), 1),
        );
    }

    public function testADownloadThatGivesUpIsToldToTheAdmins(): void
    {
        $this->liveEvents();
        // Third automatic retry: no fourth one
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_downloading);
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 1);
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 2);
        $last = $this->addStoredAttempt($download, EpisodeDownloadState::created, 3);
        $this->link = new EpisodeFileLink('https://cdn.example/fresh', 'Show_Ep_03_SUB_ITA.mp4');
        $this->downloadError = new \RuntimeException('yt-dlp exited with 1');

        $this->handle($download, $last);

        self::assertSame([], $this->dispatched, 'no retry left');
        $failures = array_values(array_filter($this->live, static fn(array $u) => $u[0] === AnimeTopics::DOWNLOAD_FAILURES));
        self::assertCount(1, $failures);
        self::assertSame($download->getId(), $failures[0][1]['id']);
        self::assertSame('yt-dlp exited with 1', $failures[0][1]['error']);
    }

    public function testAFailureWithARetryLeftIsNotToldToTheAdmins(): void
    {
        $this->liveEvents();
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->downloadError = new \RuntimeException('yt-dlp exited with 1');

        $this->handle($download, $download->getLastAttempt());

        self::assertCount(1, $this->dispatched, 'retried in 5 minutes');
        self::assertSame([], array_filter($this->live, static fn(array $u) => $u[0] === AnimeTopics::DOWNLOAD_FAILURES));
    }

    public function testScheduledRetryRunsWhileTheDownloadIsInError(): void
    {
        // The download keeps its error state while the automatic retry waits (B1)
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_downloading);
        $retry = $this->addStoredAttempt($download, EpisodeDownloadState::created, retryIndex: 1);
        $this->link = new EpisodeFileLink('https://cdn.example/fresh', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $retry);

        self::assertSame('https://cdn.example/fresh', $download->getDownloadUrl(), 'retries renew the link');
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
    }

    public function testMissingLinkOnRetryWaitsAnotherHour(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_starting);
        $download->setFile(null)->setOriginalFile(null)->setDownloadUrl(null);
        $retry = $this->addStoredAttempt($download, EpisodeDownloadState::created, retryIndex: 1);
        $this->link = new ScrapeParsingException('animeworld', 'Node extraction service returned an empty URL');

        $this->handle($download, $retry);

        self::assertSame(EpisodeDownloadState::error_starting, $download->getState());
        self::assertSame(EpisodeDownloadState::error_starting, $retry->getState());
        self::assertSame(2, $download->getLastAttempt()->getRetryIndex());
        self::assertSame(3600 * 1000, $this->dispatched[0]['delayMs']);
        self::assertSame([], $this->downloads);
    }

    public function testUnreachableNodeServiceIsRetriedSoon(): void
    {
        // A failing node service is not an episode without link: retried after 5 minutes, not an hour
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_downloading);
        $retry = $this->addStoredAttempt($download, EpisodeDownloadState::created, retryIndex: 1);
        $this->link = new SiteUnavailableException('[animeworld] The node service could not resolve the download link: timeout');

        $this->handle($download, $retry);

        self::assertSame(EpisodeDownloadState::error_downloading, $download->getState());
        self::assertSame(900 * 1000, $this->dispatched[0]['delayMs'], 'second retry of the download streak');
    }

    public function testFoundLinkGivesTheFileItsName(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::error_starting);
        $download->setFile(null)->setOriginalFile(null)->setDownloadUrl(null);
        $retry = $this->addStoredAttempt($download, EpisodeDownloadState::created, retryIndex: 1);
        $this->link = new EpisodeFileLink('https://cdn.example/x', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $retry, offset: 12);

        self::assertSame('Show_Ep_03_SUB_ITA.mp4', $download->getOriginalFile());
        self::assertSame('Show_Ep_15_SUB_ITA.mp4', $download->getFile());
        self::assertSame('15', $download->getEpisode());
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
    }

    public function testRunningDownloadIsLeftAlone(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::downloading);
        $download->getLastAttempt()->setWorker('host:1');
        $this->holdDownloadLock($download->getId());

        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
        self::assertSame(EpisodeDownloadState::downloading, $download->getState());
        // Checked again later: if the run belongs to an orphan yt-dlp, its result is recorded once it ends
        self::assertSame([['attemptId' => $download->getLastAttempt()->getId(), 'delayMs' => EpisodeDownloadMessageHandler::RUNNING_RECHECK_DELAY * 1000]], $this->dispatched);
    }

    public function testInterruptedRedownloadResumesItsTemporaryFile(): void
    {
        // A republished episode was being downloaded again when the worker died: the old file and the new partial
        // file are both on disk, and the old file must not be taken for the finished download
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::downloading, attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::downloading]);
        $download->getLastAttempt()->setWorker('host:1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4', 'old video');
        $this->writeFile('/Show/Stagione 1', EpisodeDownloadManager::redownloadName($download) . '.part', 'half');
        $this->link = new EpisodeFileLink('https://cdn.example/republished', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadManager::redownloadName($download), $this->downloads[0]['output']);
        self::assertSame('new video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
    }

    public function testRedownloadInterruptedBeforeItsFirstByteIsStartedAgain(): void
    {
        // The old file is complete and no partial file exists yet: it must not be taken for the new one
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::downloading, attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::downloading]);
        $download->getLastAttempt()->setWorker('host:1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4', 'old video');
        $this->link = new EpisodeFileLink('https://cdn.example/republished', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadManager::redownloadName($download), $this->downloads[0]['output']);
        self::assertSame('new video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testInterruptedDownloadResumes(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::downloading);
        $download->getLastAttempt()->setWorker('host:1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part');
        $this->link = new EpisodeFileLink('https://cdn.example/fresh', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $download->getLastAttempt());

        self::assertCount(1, $this->downloads);
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
    }

    public function testInterruptedDownloadWhoseFileFinishedIsRecorded(): void
    {
        // The worker was killed, but yt-dlp (which inherited the lock) finished the file
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::downloading);
        $download->getLastAttempt()->setWorker('host:1');
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
    }

    public function testLockHeldByAnOrphanYtDlpRetriesLater(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->holdDownloadLock($download->getId());

        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
        self::assertSame([['attemptId' => $download->getLastAttempt()->getId(), 'delayMs' => EpisodeDownloadMessageHandler::LOCKED_RETRY_DELAY * 1000]], $this->dispatched);
    }

    public function testRedownloadReplacesTheFileOnlyAtTheEnd(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created, attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::created]);
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4', 'old video');
        $this->link = new EpisodeFileLink('https://cdn.example/republished', 'Show_Ep_03_SUB_ITA.mp4');

        $this->handle($download, $download->getLastAttempt());

        $temporary = EpisodeDownloadManager::redownloadName($download);
        self::assertSame($temporary, $this->downloads[0]['output']);
        self::assertSame('new video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertNull($this->readFile('/Show/Stagione 1', $temporary));
        self::assertSame(EpisodeDownloadState::completed, $download->getState());
    }

    public function testFailedRedownloadKeepsTheOldFile(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created, attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::created]);
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4', 'old video');
        $this->link = new EpisodeFileLink('https://cdn.example/republished', 'Show_Ep_03_SUB_ITA.mp4');
        $this->downloadError = new \RuntimeException('yt-dlp exited with 1');

        $this->handle($download, $download->getLastAttempt());

        self::assertSame('old video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
        self::assertSame(EpisodeDownloadState::error_downloading, $download->getState());
    }

    public function testACancelledDownloadStopsWithoutPartialsRetryNorNotification(): void
    {
        $this->liveEvents();
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->meanwhile = function () use ($download): void {
            $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part');
            $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4.part-Frag12');
            $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.info.json');
            $this->writeFile('/Show/Stagione 1', 'Show_Ep_04_SUB_ITA.mp4.part');
            $download->setState(EpisodeDownloadState::cancelled);
            $download->getLastAttempt()->setState(EpisodeDownloadState::cancelled);
        };

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadState::cancelled, $download->getState());
        self::assertCount(1, $download->getAttempts(), 'no automatic retry');
        self::assertNotNull($download->getLastAttempt()->getCompleted());
        self::assertSame([], $this->dispatched);
        self::assertSame(['.', '..', 'Show_Ep_04_SUB_ITA.mp4.part'], scandir($this->libraryDir . '/Show/Stagione 1'), 'only the pieces of this download are deleted');
        self::assertSame([], array_filter($this->live, static fn(array $u) => $u[0] === AnimeTopics::DOWNLOAD_FAILURES));
        self::assertFalse($this->guard->run(fn() => $this->guard->isDownloadRunning($download->getId())));
    }

    public function testACancelledRedownloadKeepsTheOldFile(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created, attemptStates: [EpisodeDownloadState::completed, EpisodeDownloadState::created]);
        $this->writeFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4', 'old video');
        $this->link = new EpisodeFileLink('https://cdn.example/republished', 'Show_Ep_03_SUB_ITA.mp4');
        $this->meanwhile = function () use ($download): void {
            $this->writeFile('/Show/Stagione 1', EpisodeDownloadManager::redownloadName($download) . '.part');
            $download->setState(EpisodeDownloadState::cancelled);
            $download->getLastAttempt()->setState(EpisodeDownloadState::cancelled);
        };

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadState::cancelled, $download->getState());
        self::assertSame(['.', '..', 'Show_Ep_03_SUB_ITA.mp4'], scandir($this->libraryDir . '/Show/Stagione 1'));
        self::assertSame('old video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testADownloadThatEndsBeforeItIsStoppedIsCompleted(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::created);
        $this->meanwhile = static function () use ($download): void {
            $download->setState(EpisodeDownloadState::cancelled);
            $download->getLastAttempt()->setState(EpisodeDownloadState::cancelled);
        };
        $this->stopsWhenCancelled = false;

        $this->handle($download, $download->getLastAttempt());

        self::assertSame(EpisodeDownloadState::completed, $download->getState());
        self::assertSame('new video', $this->readFile('/Show/Stagione 1', 'Show_Ep_03_SUB_ITA.mp4'));
    }

    public function testTheMessageOfACancelledDownloadDoesNothing(): void
    {
        $download = $this->storedDownload(7, '3', EpisodeDownloadState::cancelled);

        // No link expected: resolving one would throw
        $this->handle($download, $download->getLastAttempt());

        self::assertSame([], $this->downloads);
        self::assertSame(EpisodeDownloadState::cancelled, $download->getState());
        self::assertSame([], $this->dispatched);
    }

    /**
     * Live events as in a worker: a publisher whose hub records the updates, published when the guard is released
     */
    private function liveEvents(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->live[] = [$update->getTopics()[0], json_decode($update->getData(), true)];

            return 'urn:uuid:test';
        });
        $this->events = new DownloadEventPublisher($hub, $this->createStub(ListAnimeRepository::class), new RequestStack());
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(AnimeLibraryGuardReleasedEvent::class, fn() => $this->events->publishPendingUnlessInRequest());
        $this->guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)), null, $dispatcher);
    }

    private function handle(EpisodeDownload $download, EpisodeDownloadAttempt $attempt, int $offset = 0): void
    {
        $this->dispatched = [];
        $this->downloads = [];

        $attempts = $this->createStub(EpisodeDownloadAttemptRepository::class);
        $attempts->method('find')->willReturnCallback(fn(int $id) => $download->getAttempts()->findFirst(fn($_, EpisodeDownloadAttempt $a) => $a->getId() === $id));
        $attempts->method('isCancelled')->willReturnCallback(static fn(int $id): bool => $attempts->find($id)?->getState() === EpisodeDownloadState::cancelled);

        $provider = $this->createStub(AnimeProviderInterface::class);
        $provider->method('resolveEpisodeFile')->willReturnCallback(function () {
            if ($this->link instanceof \Throwable) {
                throw $this->link;
            }
            return $this->link ?? throw new \LogicException('No link expected');
        });
        $providers = new AnimeProviderLocator(new ServiceLocator(['animeworld' => fn() => $provider]));

        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findFresh')->willReturn(new SeasonFolder()->setId(7)->setTracker('myanimelist')->setFolder('/Show/Stagione 1')->setEpisodeOffset($offset));

        $owners = $this->createStub(EpisodeDownloadRepository::class);
        $owners->method('findByFolderAndFile')->willReturn([]);

        $em = $this->entityManager($download);
        // What DownloadChangeCollector does after a real flush
        $this->afterFlush = $this->events === null ? null : fn() => $this->events->downloadsChanged([(int) $download->getId()]);
        $manager = new EpisodeDownloadManager(
            entityManager: $em,
            bus: $this->bus,
            providerLocator: $providers,
            folderResolver: new AnimeFolderResolver($seasons, '/0000-temp'),
            trackerLocator: new AnimeTrackerLocator(new ServiceLocator([])),
            episodeCalculator: new EpisodeNumberCalculator(),
            releaseRepository: $this->createStub(EpisodeReleaseRepository::class),
            downloadRepository: $owners,
            animeStorage: $this->storage,
            guard: $this->guard,
            retryPolicy: new DownloadRetryPolicy(),
            settings: $this->createStub(AnimeSettings::class),
            automaticFilter: $this->createStub(AutomaticDownloadFilter::class),
            logger: new NullLogger(),
        );

        $downloader = $this->createStub(EpisodeDownloaderInterface::class);
        $downloader->method('download')->willReturnCallback(function (EpisodeDownload $d, ?callable $progress, ?string $output, ?callable $isCancelled): void {
            // yt-dlp runs without the guard, holding the download lock
            $this->downloads[] = [
                'file' => $d->getFile(),
                'output' => $output,
                'lockHeld' => !$this->guard->isHeld() && $this->guard->run(fn() => $this->guard->isDownloadRunning($d->getId())),
            ];
            foreach ($progress === null ? [] : $this->progressLines as $line) {
                $progress(YtDlpProgressParser::parseLine($line));
            }
            if ($this->meanwhile !== null) {
                ($this->meanwhile)();
            }
            if ($this->stopsWhenCancelled && $isCancelled !== null && $isCancelled()) {
                throw new DownloadCancelledException('The download was cancelled.');
            }
            if ($this->downloadError !== null) {
                throw $this->downloadError;
            }
            $this->writeFile($d->getFolder(), $output ?? $d->getFile(), $this->downloadContent);
        });

        $handler = new EpisodeDownloadMessageHandler(
            logger: $this->logger ?? new NullLogger(),
            entityManager: $em,
            attemptRepository: $attempts,
            downloader: $downloader,
            manager: $manager,
            guard: $this->guard,
            providerLocator: $providers,
            animeStorage: $this->storage,
            events: $this->events,
        );

        $handler(new EpisodeDownloadMessage($attempt->getId()));
    }
}
