<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\LibraryFixConflictException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryFixIssue;
use App\AnimeBundle\Model\Library\RemovedPlan;
use App\AnimeBundle\Model\Library\RemovedPlanRow;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The removed mark of the library check: a download whose file is gone on purpose keeps its state and is marked
 * (removed_at), so that the same episode arriving again is not downloaded by itself; "Redownload" queues it again, and
 * the mark is cleared when a download of it completes. Nothing is ever deleted from disk.
 *
 * Preview first, always (mark, unmark, redownload): execution computes the preview again holding the library guard
 * and applies it only when its fingerprint is the one the user saw. See the "Library check" section of the README.
 */
class LibraryRemovedMarks
{
    public function __construct(
        private readonly EpisodeDownloadRepository $downloadRepository,
        private readonly LibraryScanner            $scanner,
        private readonly AnimeLibraryGuard         $guard,
        private readonly EpisodeDownloadManager    $downloadManager,
        private readonly EntityManagerInterface    $entityManager,
        #[Target('anime.library')]
        private readonly LoggerInterface           $auditLogger,
    ) {
    }

    /**
     * @param string $action RemovedPlan::MARK, UNMARK or REDOWNLOAD
     * @param list<int> $ids
     */
    public function preview(string $action, array $ids): RemovedPlan
    {
        $errors = [];
        $downloads = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $downloads[$id] = $this->downloadRepository->find($id);
        }
        // The series library always, and the library of every download
        $reason = $this->scanner->firstUnreachableReason([Library::series, ...array_map(
            static fn(EpisodeDownload $download): Library => $download->getLibrary(),
            array_values(array_filter($downloads)),
        )]);
        // Marking says "the file is missing", and with an unmounted disk every file looks missing; a redownload would
        // write under the empty mount point, on the system disk. Unmarking needs no disk
        if ($reason !== null && $action !== RemovedPlan::UNMARK) {
            $errors[] = new LibraryFixIssue('library_unreachable', $reason);
        }
        if ($ids === []) {
            $errors[] = new LibraryFixIssue('no_rows', 'Choose at least one download.');
        }

        /** @var array<string, array<string, LibraryEntry>|null> $listings */
        $listings = [];
        $rows = [];
        foreach ($downloads as $id => $download) {
            $row = new RemovedPlanRow($id, $download);
            $rows[] = $row;
            if ($download === null) {
                $row->reason = 'This download does not exist any more.';
                continue;
            }
            $folder = $download->getFolder() !== null ? LibraryScanner::normalizeFolder($download->getFolder()) : null;
            if ($reason === null) {
                $row->fileStatus = $folder !== null && $download->getFile() !== null
                    ? $this->scanner->fileStatus($this->listing($listings, $download->getLibrary(), $folder), (int) $download->getId(), $download->getFile())
                    : LibraryFileStatus::missing;
            }

            match ($action) {
                RemovedPlan::MARK => $this->checkMark($row, $download),
                RemovedPlan::UNMARK => $row->reason = $download->getRemovedAt() === null ? 'Not marked as removed.' : null,
                RemovedPlan::REDOWNLOAD => $this->checkRedownload($row, $download, $folder, $reason === null ? $listings : null),
                default => throw new \InvalidArgumentException(sprintf('Unknown action "%s".', $action)),
            };
        }

        return new RemovedPlan($action, $rows, $errors, $this->fingerprint($action, $rows, $errors));
    }

    /**
     * Apply a previewed action, holding the library guard.
     *
     * @param list<int> $ids
     * @return array{action: string, applied: list<int>, results: list<array{download_id: int, outcome: string, message: ?string}>}
     * @throws LibraryFixConflictException when the preview changed or nothing can be applied (with the new preview)
     * @throws AnimeLibraryBusyException when the guard stays busy, or a season folder operation waits for its recovery
     */
    public function execute(string $action, array $ids, string $fingerprint): array
    {
        return $this->guard->runOrFail(function () use ($action, $ids, $fingerprint): array {
            $plan = $this->preview($action, $ids);
            if (!$plan->canApply()) {
                throw new LibraryFixConflictException('Nothing can be applied: see the preview.', $plan->toArray());
            }
            if ($plan->fingerprint !== $fingerprint) {
                throw new LibraryFixConflictException('The downloads changed since the preview: check the new preview.', $plan->toArray());
            }

            $now = new \DateTime();
            $applied = [];
            $results = [];
            $log = [];
            foreach ($plan->eligibleRows() as $row) {
                $download = $row->download;
                \assert($download instanceof EpisodeDownload);
                switch ($action) {
                    case RemovedPlan::MARK:
                        $download->setRemovedAt($now);
                        if ($this->pendingRetry($download) !== null) {
                            // A closing attempt: the scheduled message belongs to an older attempt, so the worker drops it
                            $download->addAttempt(new EpisodeDownloadAttempt()
                                ->setState($download->getState() ?? EpisodeDownloadState::error_downloading)
                                ->setErrorMessage('Automatic retries stopped: marked as removed in the library check.')
                                ->setCompleted($now));
                        }
                        $log[] = ['Download #{id} marked as removed ({path})', ['id' => $row->downloadId, 'path' => $download->getLibrary()->display($download->getFolder(), $download->getFile())]];
                        break;
                    case RemovedPlan::UNMARK:
                        $download->setRemovedAt(null);
                        $log[] = ['Download #{id} unmarked as removed ({path})', ['id' => $row->downloadId, 'path' => $download->getLibrary()->display($download->getFolder(), $download->getFile())]];
                        break;
                    case RemovedPlan::REDOWNLOAD:
                        try {
                            // The guard is held: the retry takes it again without waiting
                            $result = $this->downloadManager->retryDownload($download);
                            $results[] = ['download_id' => $row->downloadId, 'outcome' => $result->getOutcome()->value, 'message' => $result->getMessage()];
                        } catch (DownloadActionException $e) {
                            $results[] = ['download_id' => $row->downloadId, 'outcome' => 'refused', 'message' => $e->getMessage()];
                            continue 2;
                        }
                        $this->auditLogger->notice('Download #{id} queued again from the library check ({path})', ['id' => $row->downloadId, 'path' => $download->getLibrary()->display($download->getFolder(), $download->getFile())]);
                        break;
                }
                $applied[] = $row->downloadId;
            }
            if ($action !== RemovedPlan::REDOWNLOAD) {
                $this->entityManager->flush();
            }
            // Logged once saved
            foreach ($log as [$message, $context]) {
                $this->auditLogger->notice($message, $context);
            }

            return ['action' => $action, 'applied' => $applied, 'results' => $results];
        });
    }

    /**
     * Mark: a completed download (or one failed or cancelled after a completed attempt) whose file is missing, not marked yet.
     */
    private function checkMark(RemovedPlanRow $row, EpisodeDownload $download): void
    {
        $state = $download->getState();
        $row->reason = match (true) {
            $download->getRemovedAt() !== null => 'Already marked as removed.',
            $state === null || $state->isRejected() => 'A refused download has no file.',
            $state === EpisodeDownloadState::created || $state === EpisodeDownloadState::downloading => 'It is queued or being downloaded.',
            ($state->isError() || $state === EpisodeDownloadState::cancelled) && !$download->hasCompletedAttempt() => 'It never completed: it has no file to remove.',
            $row->fileStatus === LibraryFileStatus::present => 'Its file is on disk.',
            $row->fileStatus === LibraryFileStatus::partial => 'Only pieces of a download are on disk: "Retry" in the download detail resumes it.',
            $row->fileStatus === null => 'The library cannot be read.',
            default => null,
        };
        $retry = $row->reason === null ? $this->pendingRetry($download) : null;
        if ($retry !== null) {
            $row->warnings[] = new LibraryFixIssue('retry_pending', sprintf('An automatic retry is due at %s: it will be stopped.', $retry->format('Y-m-d H:i')));
        }
    }

    /**
     * Redownload: a marked download that is not queued nor being downloaded.
     *
     * @param array<string, array<string, LibraryEntry>|null>|null $listings null when the library cannot be read
     */
    private function checkRedownload(RemovedPlanRow $row, EpisodeDownload $download, ?string $folder, ?array $listings): void
    {
        $state = $download->getState();
        $row->reason = match (true) {
            $download->getRemovedAt() === null => 'Not marked as removed.',
            $state === null || $state->isRejected() => 'A refused download cannot be downloaded again.',
            $state === EpisodeDownloadState::created || $state === EpisodeDownloadState::downloading => 'It is already queued or being downloaded.',
            default => null,
        };
        if ($row->reason !== null) {
            return;
        }
        $row->warnings[] = new LibraryFixIssue('may_fail', 'For old episodes the provider page may be gone: the download may fail, and the mark stays until a download completes.');
        if ($listings !== null && $folder !== null && $this->listing($listings, $download->getLibrary(), $folder) === null) {
            $row->warnings[] = new LibraryFixIssue('folder_missing', sprintf('The folder %s does not exist: the download creates it again at that path.', $download->getLibrary()->display($folder)));
        }
    }

    /**
     * When the automatic retry scheduled after a failure is due, if one is waiting.
     */
    private function pendingRetry(EpisodeDownload $download): ?\DateTimeInterface
    {
        $last = $download->getLastAttempt();

        return $download->getState()?->isError() && $last?->getState() === EpisodeDownloadState::created ? $last->getScheduledAt() : null;
    }

    /**
     * @param list<RemovedPlanRow> $rows
     * @param list<LibraryFixIssue> $errors
     */
    private function fingerprint(string $action, array $rows, array $errors): string
    {
        return hash('sha256', serialize([
            $action,
            array_map(static fn(LibraryFixIssue $issue): string => $issue->code, $errors),
            array_map(static fn(RemovedPlanRow $row): array => [
                $row->downloadId,
                $row->download?->getState()?->value,
                $row->download?->getLibrary()->value,
                $row->download?->getFolder(),
                $row->download?->getFile(),
                $row->download?->getRemovedAt()?->format(\DATE_ATOM),
                $row->download?->getLastAttempt()?->getId(),
                $row->download?->getLastAttempt()?->getState()?->value,
                $row->fileStatus?->value,
                $row->reason,
            ], $rows),
        ]));
    }

    /**
     * @param array<string, array<string, LibraryEntry>|null> $listings
     * @return array<string, LibraryEntry>|null
     */
    private function listing(array &$listings, Library $library, string $folder): ?array
    {
        $key = $library->value . "\0" . $folder;
        if (!array_key_exists($key, $listings)) {
            $listings[$key] = $this->scanner->listFolder($library, $folder);
        }

        return $listings[$key];
    }
}
