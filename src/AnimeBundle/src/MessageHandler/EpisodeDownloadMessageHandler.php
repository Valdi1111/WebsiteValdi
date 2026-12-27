<?php

namespace App\AnimeBundle\MessageHandler;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Exception\AnimeLibraryRecoveryNeededException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\LibraryUnavailableException;
use App\AnimeBundle\Exception\ProviderFetchException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Message\EpisodeDownloadMessage;
use App\AnimeBundle\Model\DownloadProgress;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\EpisodeFileLink;
use App\AnimeBundle\Repository\EpisodeDownloadAttemptRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\AnimeProviderLocator;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\Downloader\EpisodeDownloaderInterface;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\Live\DownloadEventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs one download attempt (see the bundle README, "Worker").
 *
 * 1. Outside the guard: renew the download link when the attempt is a retry (network).
 * 2. Under the guard: re-read everything, check that the attempt is still the latest one and that the download
 *    may start, take the download lock and mark it "downloading".
 * 3. Outside the guard: run yt-dlp, holding only the download lock (yt-dlp inherits it). When the attempt is cancelled
 *    meanwhile (EpisodeDownloadManager::cancelDownload(), another process), yt-dlp is stopped within a few seconds.
 * 4. Under the guard: record the result (and the next automatic retry), or delete the partial files of a cancelled
 *    attempt, then release the download lock.
 *
 * Live downloads (see the bundle README): the yt-dlp progress is published during step 3, at most once per second
 * (DownloadEventPublisher::publishProgress()), and logged at the same pace. A download that gives up (no automatic
 * retry left, or refused for a file collision) is queued for the admins' notification once it is saved; the state
 * changes themselves are collected from the flushes, and everything queued is published when the guard is released.
 *
 * Not a readonly class: services using locks may become lazy.
 */
#[AsMessageHandler]
class EpisodeDownloadMessageHandler
{
    /** Delay before trying again a message whose download lock is held by a yt-dlp still running */
    public const int LOCKED_RETRY_DELAY = 60;

    /**
     * Delay before checking again a "downloading" download whose lock is held: its worker died (its message came
     * back) but the yt-dlp it started still writes. When yt-dlp ends, the next check records the result.
     */
    public const int RUNNING_RECHECK_DELAY = 600;

    /** Delay before checking again a download whose result could not be recorded */
    public const int FINISH_RETRY_DELAY = 300;

    public function __construct(
        #[Target('anime.episode_downloader')]
        private readonly LoggerInterface                  $logger,
        private readonly EntityManagerInterface           $entityManager,
        private readonly EpisodeDownloadAttemptRepository $attemptRepository,
        private readonly EpisodeDownloaderInterface       $downloader,
        private readonly EpisodeDownloadManager           $manager,
        private readonly AnimeLibraryGuard                $guard,
        private readonly AnimeProviderLocator             $providerLocator,
        private readonly AnimeStorage                     $animeStorage,
        private readonly ?DownloadEventPublisher          $events = null,
    ) {
    }

    public function __invoke(EpisodeDownloadMessage $message): void
    {
        $attemptId = $message->getAttemptId();

        // 1. Renew the link outside the guard, only for an attempt that is still the latest one
        $attempt = $this->attemptRepository->find($attemptId);
        $download = $attempt?->getEpisodeDownload();
        if ($download === null) {
            $this->logger->info("No episode download attempt #$attemptId found");
            return;
        }
        if ($download->getLastAttempt()?->getId() !== $attemptId) {
            $this->logger->info("Skipping attempt #$attemptId of download #{$download->getId()}: a newer attempt exists");
            return;
        }
        if ($attempt->getState() === EpisodeDownloadState::cancelled) {
            $this->logger->info("Skipping attempt #$attemptId of download #{$download->getId()}: it was cancelled");
            return;
        }

        $link = null;
        $linkError = null;
        if ($this->needsFreshLink($download, $attempt)) {
            try {
                $link = $this->providerLocator->get($download->getProvider())->resolveEpisodeFile($download->getEpisodeUrl());
            } catch (\Throwable $e) {
                $linkError = $e;
            }
        }

        // 2. Claim the download
        try {
            $claim = $this->guard->run(fn(): ?array => $this->claim($attemptId, $link, $linkError));
        } catch (AnimeLibraryRecoveryNeededException|LibraryUnavailableException $e) {
            // A season folder operation waits for its recovery, or the films library folder is missing (an unmounted
            // disk, never created here): try again later
            $this->logger->warning("Attempt #$attemptId postponed: " . $e->getMessage());
            $this->manager->dispatch($attempt, self::FINISH_RETRY_DELAY);
            return;
        }
        if ($claim === null) {
            return;
        }
        /** @var SharedLockInterface $lock */
        [$lock, $download, $outputFile] = $claim;

        // 3. Download, holding only the download lock
        $error = null;
        try {
            $this->downloader->download($download, $this->progressLogger((int) $download->getId()), $outputFile, fn(): bool => $this->isCancelled($attemptId));
        } catch (\Throwable $e) {
            $error = $e;
        }

        // 4. Record the result, then release the download lock (still under the guard). A pending season folder
        // operation does not stop this: the download was running, so no operation could include it.
        try {
            $this->guard->run(function () use ($attemptId, $outputFile, $error, $lock): void {
                try {
                    $this->finish($attemptId, $outputFile, $error);
                } finally {
                    $lock->release();
                }
            }, checkPending: false);
        } catch (\Throwable $e) {
            // The download stays "downloading" with a free lock (interrupted): check it again later, when the resume
            // path records a finished file or downloads the rest
            $this->logger->error("Could not record the result of attempt #$attemptId: " . $e->getMessage(), ['exception' => $e]);
            $this->manager->dispatch($attempt, self::FINISH_RETRY_DELAY);
        }
    }

    /**
     * Must run holding the guard.
     *
     * @return array{0: SharedLockInterface, 1: EpisodeDownload, 2: ?string}|null lock, download and temporary output
     *         name (null = the final name), or null when nothing must be downloaded
     */
    private function claim(int $attemptId, ?EpisodeFileLink $link, ?\Throwable $linkError): ?array
    {
        // Another process may have changed the download while this one was waiting: read everything again
        $this->entityManager->clear();
        $attempt = $this->attemptRepository->find($attemptId);
        $download = $attempt?->getEpisodeDownload();
        if ($download === null || $download->getLastAttempt()?->getId() !== $attemptId) {
            return null;
        }
        if (!in_array($attempt->getState(), [EpisodeDownloadState::created, EpisodeDownloadState::downloading], true)) {
            return null; // the attempt already ran (duplicate message)
        }

        switch ($download->getState()) {
            case EpisodeDownloadState::completed:
            case EpisodeDownloadState::cancelled:
            case EpisodeDownloadState::rejected_provider:
            case EpisodeDownloadState::rejected_collision:
                return null;
            case EpisodeDownloadState::downloading:
                if ($this->manager->isRunning($download)) {
                    // Another worker, or a yt-dlp left running by a killed worker: check again later, so that the
                    // result of an orphan yt-dlp is recorded once it ends (a duplicate check is harmless: an
                    // attempt that already ran is skipped)
                    $this->manager->dispatch($attempt, self::RUNNING_RECHECK_DELAY);
                    return null;
                }
                // Interrupted: if yt-dlp finished the file anyway, just record it. Not for a redownload: the file on
                // disk is then the old one, and the new one may not even have been started.
                if (!$download->hasCompletedAttempt() && $this->manager->isFinishedOnDisk($download)) {
                    $this->manager->markCompleted($download);
                    $this->entityManager->flush();
                    $this->logger->info("Interrupted download #{$download->getId()} had already finished");
                    return null;
                }
                break; // resume
            default:
                // created, or error_* with a scheduled automatic retry (this attempt is the latest one)
                break;
        }

        if ($linkError !== null) {
            // No link on the page yet: hourly retries. The provider or the node service could not answer: a
            // download error, retried after 5, 15 and 45 minutes.
            $failure = $linkError instanceof SiteUnavailableException || $linkError instanceof ProviderFetchException
                ? EpisodeDownloadState::error_downloading
                : EpisodeDownloadState::error_starting;
            $this->recordFailure($download, $attempt, $failure, $linkError);
            return null;
        }

        if ($link !== null) {
            $download->setDownloadUrl($link->getDownloadUrl());
            if ($download->getFile() === null) {
                try {
                    $owner = $this->manager->assignFolderAndFile($download, $this->manager->triggerIdentifier($download), $link->getFilename());
                } catch (InvalidEpisodeNumberException $e) {
                    // A season offset that makes the episode negative: a configuration error, no automatic retry
                    $this->recordFailure($download, $attempt, EpisodeDownloadState::error_starting, $e, retry: false);
                    return null;
                }
                if ($owner !== null) {
                    $message = sprintf('The file %s belongs to download #%d.', $owner->getLibrary()->display($owner->getFolder(), $owner->getFile()), $owner->getId());
                    $download->setState(EpisodeDownloadState::rejected_collision)->setAcceptedAt(null);
                    $attempt->setState(EpisodeDownloadState::rejected_collision)->setErrorMessage($message)->setCompleted(new \DateTime());
                    $this->entityManager->flush();
                    $this->events?->downloadFailed($download, $message);
                    return null;
                }
            }
        }

        if ($download->getDownloadUrl() === null || $download->getFile() === null) {
            $this->recordFailure($download, $attempt, EpisodeDownloadState::error_starting, 'No download link found.');
            return null;
        }

        $lock = $this->guard->acquireDownloadLock($download->getId());
        if ($lock === null) {
            // A yt-dlp left running by a killed worker still writes this download: try again later
            $this->logger->info("Download #{$download->getId()} is locked by another process, retrying in " . self::LOCKED_RETRY_DELAY . " s");
            $this->manager->dispatch($attempt, self::LOCKED_RETRY_DELAY);
            return null;
        }

        // A completed download downloaded again (republished episode, manual retry): keep the old file until the
        // new one is complete, then replace it
        $outputFile = $download->hasCompletedAttempt() && $this->manager->fileExists($download)
            ? EpisodeDownloadManager::redownloadName($download)
            : null;

        $now = new \DateTime();
        $download->setState(EpisodeDownloadState::downloading)->setStarted($now)->setCompleted(null);
        $attempt->setState(EpisodeDownloadState::downloading)
            ->setStarted($now)
            ->setWorker(substr(gethostname() . ':' . getmypid(), 0, 100));
        $this->entityManager->flush();

        return [$lock, $download, $outputFile];
    }

    /**
     * Must run holding the guard.
     */
    private function finish(int $attemptId, ?string $outputFile, ?\Throwable $error): void
    {
        $this->entityManager->clear();
        $attempt = $this->attemptRepository->find($attemptId);
        $download = $attempt?->getEpisodeDownload();
        if ($download === null) {
            $this->logger->error("Attempt #$attemptId disappeared while downloading");
            return;
        }

        // Cancelled while it ran: the state is saved already, and it is not a failure (no retry, no notification)
        if ($error !== null && $attempt->getState() === EpisodeDownloadState::cancelled) {
            $this->manager->discardPartials($download);
            $attempt->setCompleted(new \DateTime());
            $this->entityManager->flush();
            $this->logger->info("Stopped the cancelled download #{$download->getId()} (attempt #$attemptId)");
            return;
        }

        if ($error !== null) {
            $this->recordFailure($download, $attempt, EpisodeDownloadState::error_downloading, $error);
            return;
        }

        if ($outputFile !== null) {
            // Replace the previous file with the new one (it is this download's own file)
            $folder = $download->getFolder();
            $this->animeStorage->of($download->getLibrary())->move(Path::join($folder, $outputFile), Path::join($folder, $download->getFile()));
        }

        $now = new \DateTime();
        // A removed mark (library check) is cleared: the file is back ("Redownload")
        $download->setState(EpisodeDownloadState::completed)->setCompleted($now)->setRemovedAt(null);
        $attempt->setState(EpisodeDownloadState::completed)
            ->setCompleted($now)
            ->setErrorMessage(null)
            ->setErrorTrace(null);
        $this->entityManager->flush();

        $this->logger->info("Downloaded episode successfully", [
            'id' => $download->getId(),
            'attempt_id' => $attempt->getId(),
            'file' => $download->getFile(),
        ]);
    }

    /**
     * Record a failed attempt and schedule the next automatic retry, if any. Must run holding the guard.
     */
    private function recordFailure(EpisodeDownload $download, EpisodeDownloadAttempt $attempt, EpisodeDownloadState $state, \Throwable|string $error, bool $retry = true): void
    {
        $download->setState($state);
        $attempt->setState($state)
            ->setErrorMessage($error instanceof \Throwable ? $error->getMessage() : $error)
            ->setErrorTrace($error instanceof \Throwable ? $error->getTraceAsString() : null)
            ->setCompleted(new \DateTime());

        $retry = $retry ? $this->manager->scheduleAutomaticRetry($download, $state) : null;
        $this->entityManager->flush();
        // Gave up: no automatic retry left (or none wanted). Only now that it is saved
        if ($retry === null) {
            $this->events?->downloadFailed($download, (string) $attempt->getErrorMessage());
        }

        $this->logger->error("Failed episode download #{$download->getId()} (attempt #{$attempt->getId()}): " . $attempt->getErrorMessage(), [
            'exception' => $error instanceof \Throwable ? $error : null,
            'next_retry_in' => $retry[1] ?? null,
        ]);

        if ($retry !== null) {
            $this->manager->dispatch($retry[0], $retry[1]);
        }
    }

    /**
     * The first attempt uses the link just scraped; retries, resumed downloads and downloads without a link
     * need a fresh one (download links expire).
     */
    private function needsFreshLink(EpisodeDownload $download, EpisodeDownloadAttempt $attempt): bool
    {
        return $download->getAttempts()->first() !== $attempt
            || $download->getDownloadUrl() === null
            || $download->getState() === EpisodeDownloadState::downloading;
    }

    /**
     * Asked while yt-dlp runs. Never throws: a database that does not answer must not stop the download.
     */
    private function isCancelled(int $attemptId): bool
    {
        try {
            return $this->attemptRepository->isCancelled($attemptId);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Progress callback of a download: publishes it for the pages and logs it, at most once per second (the last line
     * always). Never throws: a hub or a log that fails must not stop yt-dlp.
     *
     * @return callable(DownloadProgress): void
     */
    private function progressLogger(int $downloadId): callable
    {
        $loggedAt = 0.0;

        return function (DownloadProgress $progress) use ($downloadId, &$loggedAt): void {
            try {
                if ($this->events !== null) {
                    if (!$this->events->publishProgress($downloadId, $progress)) {
                        return;
                    }
                } elseif (!$progress->finished && microtime(true) - $loggedAt < DownloadEventPublisher::PROGRESS_INTERVAL) {
                    return;
                }
                $loggedAt = microtime(true);
                $this->logger->info("Downloading #$downloadId: " . $progress->describe(), $progress->toArray());
            } catch (\Throwable) {
                // The download goes on
            }
        };
    }
}
