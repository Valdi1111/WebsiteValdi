<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\LibraryFixConflictException;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\RemovedPlan;
use App\AnimeBundle\Model\Library\RemovedPlanRow;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\Library\LibraryRemovedMarks;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The removed mark of the library check: which downloads each action applies to, and what it changes.
 */
class LibraryRemovedMarksTest extends AnimeDownloadTestCase
{
    private const int MAL_ID = 999;
    private const string SEASON = '/Show/Stagione 1';

    /** @var list<EpisodeDownload> */
    private array $downloads = [];
    /** @var list<int> downloads given to retryDownload() */
    private array $retried = [];

    protected function setUp(): void
    {
        parent::setUp();
        new Filesystem()->mkdir([$this->libraryDir . '/0000-temp', $this->libraryDir . self::SEASON]);
    }

    public function testMarkTakesOnlyTheDownloadsWhoseFileIsGone(): void
    {
        $gone = $this->download(1, EpisodeDownloadState::completed);
        $onDisk = $this->download(2, EpisodeDownloadState::completed);
        $this->writeFile(self::SEASON, 'Show_Ep_02_SUB_ITA.mp4');
        $partial = $this->download(3, EpisodeDownloadState::completed);
        $this->writeFile(self::SEASON, 'Show_Ep_03_SUB_ITA.mp4.part');
        $neverCompleted = $this->download(4, EpisodeDownloadState::error_downloading);
        $marked = $this->download(5, EpisodeDownloadState::completed)->setRemovedAt(new \DateTime());

        $plan = $this->marks()->preview(RemovedPlan::MARK, $this->ids($gone, $onDisk, $partial, $neverCompleted, $marked));

        self::assertSame([true, false, false, false, false], array_map(static fn(RemovedPlanRow $row) => $row->isEligible(), $plan->rows));
        self::assertSame('Its file is on disk.', $plan->rows[1]->reason);
        self::assertStringContainsString('"Retry"', (string) $plan->rows[2]->reason);
        self::assertSame('It never completed: it has no file to remove.', $plan->rows[3]->reason);
        self::assertSame('Already marked as removed.', $plan->rows[4]->reason);
        self::assertSame(['eligible' => 1, 'excluded' => 4], $plan->toArray()['summary']);
    }

    /**
     * A failed redownload with an automatic retry waiting: marking it stops the retry with a closing attempt, so the
     * scheduled message (of an older attempt) is dropped by the worker.
     */
    public function testMarkStopsAPendingAutomaticRetry(): void
    {
        $download = $this->download(1, EpisodeDownloadState::error_downloading, [EpisodeDownloadState::completed, EpisodeDownloadState::error_downloading]);
        $scheduled = $this->addStoredAttempt($download, EpisodeDownloadState::created, 1)->setScheduledAt(new \DateTime('+5 minutes'));
        $marks = $this->marks();

        $plan = $marks->preview(RemovedPlan::MARK, [$download->getId()]);
        self::assertTrue($plan->canApply());
        self::assertSame('retry_pending', $plan->rows[0]->warnings[0]->code);

        $result = $marks->execute(RemovedPlan::MARK, [$download->getId()], $plan->fingerprint);

        self::assertSame([$download->getId()], $result['applied']);
        self::assertNotNull($download->getRemovedAt());
        self::assertNotSame($scheduled, $download->getLastAttempt());
        self::assertSame(EpisodeDownloadState::error_downloading, $download->getLastAttempt()->getState());
        self::assertStringContainsString('Automatic retries stopped', (string) $download->getLastAttempt()->getErrorMessage());
        self::assertSame(EpisodeDownloadState::error_downloading, $download->getState(), 'the state stays');
    }

    public function testACancelledRedownloadCanBeMarkedOnlyWhenItCompletedOnce(): void
    {
        $once = $this->download(1, EpisodeDownloadState::cancelled, [EpisodeDownloadState::completed, EpisodeDownloadState::cancelled]);
        $never = $this->download(2, EpisodeDownloadState::cancelled);

        $plan = $this->marks()->preview(RemovedPlan::MARK, $this->ids($once, $never));

        self::assertNull($plan->rows[0]->reason);
        self::assertSame('It never completed: it has no file to remove.', $plan->rows[1]->reason);
    }

    public function testMarkNeedsTheLibrary(): void
    {
        $gone = $this->download(1, EpisodeDownloadState::completed);
        new Filesystem()->remove($this->libraryDir . '/0000-temp');

        $plan = $this->marks()->preview(RemovedPlan::MARK, [$gone->getId()]);

        self::assertSame('library_unreachable', $plan->errors[0]->code);
        self::assertFalse($plan->canApply());
    }

    /**
     * With an unmounted disk a redownload would write under the empty mount point, on the system disk.
     */
    public function testRedownloadNeedsTheLibraryButUnmarkDoesNot(): void
    {
        $marked = $this->download(1, EpisodeDownloadState::completed)->setRemovedAt(new \DateTime());
        new Filesystem()->remove($this->libraryDir . '/0000-temp');

        self::assertSame('library_unreachable', $this->marks()->preview(RemovedPlan::REDOWNLOAD, [$marked->getId()])->errors[0]->code);
        self::assertTrue($this->marks()->preview(RemovedPlan::UNMARK, [$marked->getId()])->canApply());
    }

    public function testUnmark(): void
    {
        $marked = $this->download(1, EpisodeDownloadState::completed)->setRemovedAt(new \DateTime());
        $notMarked = $this->download(2, EpisodeDownloadState::completed);
        $marks = $this->marks();

        $plan = $marks->preview(RemovedPlan::UNMARK, $this->ids($marked, $notMarked));
        $marks->execute(RemovedPlan::UNMARK, $this->ids($marked, $notMarked), $plan->fingerprint);

        self::assertNull($marked->getRemovedAt());
        self::assertSame('Not marked as removed.', $plan->rows[1]->reason);
    }

    public function testRedownloadQueuesTheMarkedDownloadsAndSaysWhatMayHappen(): void
    {
        $inGoneFolder = $this->download(1, EpisodeDownloadState::completed, folder: '/Gone/Stagione 1')->setRemovedAt(new \DateTime());
        $refused = $this->download(2, EpisodeDownloadState::completed)->setRemovedAt(new \DateTime());
        $queued = $this->download(3, EpisodeDownloadState::created)->setRemovedAt(new \DateTime());
        $marks = $this->marks(refuse: [$refused->getId()]);

        $plan = $marks->preview(RemovedPlan::REDOWNLOAD, $this->ids($inGoneFolder, $refused, $queued));
        self::assertSame(['may_fail', 'folder_missing'], array_map(static fn($w) => $w->code, $plan->rows[0]->warnings));
        self::assertSame('It is already queued or being downloaded.', $plan->rows[2]->reason);

        $result = $marks->execute(RemovedPlan::REDOWNLOAD, $this->ids($inGoneFolder, $refused, $queued), $plan->fingerprint);

        self::assertSame([$inGoneFolder->getId(), $refused->getId()], $this->retried);
        self::assertSame([$inGoneFolder->getId()], $result['applied']);
        self::assertSame(['retried', 'refused'], array_column($result['results'], 'outcome'));
        self::assertNotNull($inGoneFolder->getRemovedAt(), 'the mark stays until the download completes');
    }

    public function testAChangedDownloadRefusesTheAction(): void
    {
        $gone = $this->download(1, EpisodeDownloadState::completed);
        $marks = $this->marks();
        $fingerprint = $marks->preview(RemovedPlan::MARK, [$gone->getId()])->fingerprint;

        // The file came back after the preview
        $this->writeFile(self::SEASON, 'Show_Ep_01_SUB_ITA.mp4');

        $this->expectException(LibraryFixConflictException::class);
        $marks->execute(RemovedPlan::MARK, [$gone->getId()], $fingerprint);
    }

    /**
     * @param list<int> $refuse downloads whose retry is refused
     */
    private function marks(array $refuse = []): LibraryRemovedMarks
    {
        $repository = $this->createStub(EpisodeDownloadRepository::class);
        $repository->method('find')->willReturnCallback(fn(int $id): ?EpisodeDownload => array_find($this->downloads, static fn(EpisodeDownload $d) => $d->getId() === $id));
        $manager = $this->createStub(EpisodeDownloadManager::class);
        $manager->method('retryDownload')->willReturnCallback(function (EpisodeDownload $download) use ($refuse): EpisodeDownloadResult {
            $this->retried[] = $download->getId();
            if (in_array($download->getId(), $refuse, true)) {
                throw new DownloadActionException('The episode is being downloaded right now.');
            }

            return new EpisodeDownloadResult(EpisodeDownloadOutcome::retried, $download);
        });

        return new LibraryRemovedMarks($repository, new LibraryScanner(new LibraryRoots($this->libraryDir), '/0000-temp'), $this->guard, $manager, $this->entityManager(...$this->downloads), new NullLogger());
    }

    /**
     * @param list<EpisodeDownloadState> $attempts
     */
    private function download(int $page, EpisodeDownloadState $state, array $attempts = [], string $folder = self::SEASON): EpisodeDownload
    {
        $download = $this->storedDownload(self::MAL_ID, (string) $page, $state, folder: $folder, attemptStates: $attempts);
        $this->downloads[] = $download;

        return $download;
    }

    /**
     * @return list<int>
     */
    private function ids(EpisodeDownload ...$downloads): array
    {
        return array_map(static fn(EpisodeDownload $d): int => $d->getId(), $downloads);
    }
}
