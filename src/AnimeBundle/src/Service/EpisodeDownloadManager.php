<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Entity\EpisodeDownloadTracker;
use App\AnimeBundle\Entity\EpisodeRelease;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\AutomaticDownloadRefusedException;
use App\AnimeBundle\Exception\CacheAnimeNotFoundException;
use App\AnimeBundle\Exception\DownloadActionException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\LibraryUnavailableException;
use App\AnimeBundle\Exception\ProviderFetchException;
use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Message\EpisodeDownloadMessage;
use App\AnimeBundle\Model\EpisodeDownloadOutcome;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeDownloadResult;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\EpisodeReleaseRepository;
use App\AnimeBundle\Service\Provider\AnimeProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Creates, retries, cancels and switches episode downloads (see the bundle README, "Download pipeline").
 *
 * Scraping (network) always happens outside the library guard; every decision that reads or changes downloads,
 * season folders or file names happens inside it, on data read fresh from the database.
 *
 * Not a readonly class: services using locks may become lazy, and a lazy proxy cannot extend a readonly class.
 */
class EpisodeDownloadManager
{
    /** Prefix of the temporary file used when a completed download is downloaded again */
    public const string REDOWNLOAD_PREFIX = '.redownload-';

    /** A cancelled download whose worker has not stopped yt-dlp yet */
    public const string STILL_STOPPING = 'The download was cancelled and is still being stopped: try again in a few seconds.';

    /** How long a run started before the download lock existed is considered running (see isRunning()) */
    public const int LEGACY_RUN_SECONDS = 1800;

    /** Downloads created in the current guarded batch, not flushed yet, by series key */
    private array $batch = [];

    /** The current batch is not saved (dry run): nothing is deleted on disk either */
    private bool $dryRun = false;

    /** Nobody asked for the current batch (!EpisodeDownloadRequest::isManual()): a cancelled or deleted download is not queued again */
    private bool $automatic = false;

    /** @var list<EpisodeDownload> downloads retired by the episode being processed (see processScraped()) */
    private array $retiredByEpisode = [];

    public function __construct(
        private readonly EntityManagerInterface    $entityManager,
        private readonly MessageBusInterface       $bus,
        private readonly AnimeProviderLocator      $providerLocator,
        private readonly AnimeFolderResolver       $folderResolver,
        private readonly AnimeTrackerLocator       $trackerLocator,
        private readonly EpisodeNumberCalculator   $episodeCalculator,
        private readonly EpisodeReleaseRepository  $releaseRepository,
        private readonly EpisodeDownloadRepository $downloadRepository,
        private readonly AnimeStorage              $animeStorage,
        private readonly AnimeLibraryGuard         $guard,
        private readonly DownloadRetryPolicy       $retryPolicy,
        private readonly AnimeSettings             $settings,
        private readonly AutomaticDownloadFilter   $automaticFilter,
        #[Target('anime.episode_downloader')]
        private readonly LoggerInterface           $logger,
    ) {
    }

    /**
     * Scrape a provider page and create, retry or refuse a download for each of its episodes.
     *
     * @param bool $wait wait for the library guard as long as needed (workers, commands); false for web requests
     * @return list<EpisodeDownloadResult>
     * @throws CacheAnimeNotFoundException when filtering and the anime is not in any cached list
     * @throws AutomaticDownloadRefusedException when filtering an automatic request (see AutomaticDownloadFilter and
     *         checkMainProvider())
     * @throws InvalidEpisodeNumberException when the season offset makes an episode negative
     * @throws \App\AnimeBundle\Exception\AnimeLibraryBusyException when !$wait and the guard stays busy
     */
    public function processDownloadRequest(EpisodeDownloadRequest $downloadReq, ?AnimeProviderInterface $provider = null, bool $wait = true): array
    {
        $provider ??= $this->providerLocator->getService($downloadReq);
        $scrapedDtos = $provider->scrapeEpisodes($downloadReq);

        $operation = fn(): array => $this->processScraped($downloadReq, $scrapedDtos);

        return $wait ? $this->guard->run($operation) : $this->guard->runOrFail($operation);
    }

    /**
     * Check the home of the main provider for new episodes and queue them (scheduled every 5 minutes).
     *
     * A home entry is recorded in anime_episode_release (and never checked again) once handled. It is NOT recorded, so the
     * next run checks it again, when its page cannot be read or when the same episode is being downloaded right now.
     *
     * @return list<EpisodeDownloadResult>
     */
    public function checkNewEpisodes(): array
    {
        $providerName = $this->settings->mainProvider();
        $provider = $this->providerLocator->get($providerName);

        // While a season folder operation waits for its recovery nothing can be recorded: do not scrape for nothing
        try {
            $this->guard->run(static fn() => null);
        } catch (AnimeLibraryBusyException $e) {
            $this->logger->warning("Skipping {provider} check: {message}", ['provider' => $providerName, 'message' => $e->getMessage()]);
            return [];
        }

        try {
            $urlPaths = $provider->fetchLatestEpisodeUrls();
        } catch (SiteUnavailableException|ProviderFetchException|ScrapeParsingException $e) {
            $this->logger->warning("Skipping {provider} check: {message}", [
                'provider' => $providerName,
                'message' => $e->getMessage(),
            ]);
            return [];
        }

        $results = [];
        foreach ($urlPaths as $urlPath) {
            if ($this->releaseRepository->findOneBy(['provider' => $providerName, 'episodeUrl' => $urlPath])) {
                continue;
            }

            $downloadReq = new EpisodeDownloadRequest()->setUrl($provider->getWebsiteUrl() . $urlPath);

            try {
                $scraped = $provider->scrapeEpisodes($downloadReq);
            } catch (SiteUnavailableException|ProviderFetchException|ScrapeParsingException $e) {
                // Not recorded as released: the next run tries this page again
                $this->logger->warning("Skipping {url}: {message}", ['url' => $urlPath, 'message' => $e->getMessage()]);
                continue;
            }

            try {
                $pageResults = $this->guard->run(function () use ($downloadReq, $scraped): array {
                    // Decide on fresh data: the previous pages may have loaded downloads that changed since
                    $this->entityManager->clear();
                    return $this->processScraped($downloadReq, $scraped);
                });
            } catch (AnimeLibraryBusyException $e) {
                // A season folder operation waits for its recovery: try this page again at the next run
                $this->logger->warning("Skipping {url}: {message}", ['url' => $urlPath, 'message' => $e->getMessage()]);
                continue;
            } catch (CacheAnimeNotFoundException) {
                // Not in the user's lists: never checked again
                $this->entityManager->clear();
                $this->recordRelease($providerName, $urlPath);
                continue;
            } catch (AutomaticDownloadRefusedException $e) {
                // In the user's lists, but not to download automatically: never checked again
                $this->logger->info("Skipping {url}: {message}", ['url' => $urlPath, 'message' => $e->getMessage()]);
                $this->entityManager->clear();
                $this->recordRelease($providerName, $urlPath);
                continue;
            } catch (InvalidEpisodeNumberException $e) {
                // A season offset that makes the episode negative is a configuration error: report it once.
                // The episodes of the page handled before the error are dropped with the entity manager.
                $this->entityManager->clear();
                $this->logger->error("Skipping {url}: {message}", ['url' => $urlPath, 'message' => $e->getMessage()]);
                $this->recordRelease($providerName, $urlPath);
                continue;
            }

            $inProgress = array_filter($pageResults, static fn(EpisodeDownloadResult $r) => $r->getOutcome() === EpisodeDownloadOutcome::in_progress);
            if ($inProgress === []) {
                $this->recordRelease($providerName, $urlPath);
            }

            array_push($results, ...$pageResults);
        }

        return $results;
    }

    /**
     * Manual retry. A completed download whose file exists is downloaded again and replaced at the end.
     *
     * @param bool $wait see processDownloadRequest()
     * @throws DownloadActionException when the download is running or rejected
     */
    public function retryDownload(EpisodeDownload $download, bool $wait = true): EpisodeDownloadResult
    {
        $operation = function () use ($download): EpisodeDownloadResult {
            $this->entityManager->refresh($download);
            $state = $download->getState();

            if ($state === EpisodeDownloadState::cancelled && $this->isRunning($download)) {
                throw new DownloadActionException(self::STILL_STOPPING);
            }
            if ($state?->isRejected()) {
                throw new DownloadActionException($state === EpisodeDownloadState::rejected_provider
                    ? 'This download was refused because the series follows another provider: use "Switch provider and download".'
                    : 'This download was refused because its file belongs to another download.');
            }

            if ($state === EpisodeDownloadState::downloading) {
                if ($this->isRunning($download)) {
                    throw new DownloadActionException('The episode is being downloaded right now.');
                }
                // Interrupted, but yt-dlp (left running by a killed worker) finished the file: nothing to redo.
                // Not for a redownload: the file on disk is then the old one.
                if (!$download->hasCompletedAttempt() && $this->isFinishedOnDisk($download)) {
                    $this->markCompleted($download);
                    $this->entityManager->flush();
                    return new EpisodeDownloadResult(EpisodeDownloadOutcome::already_downloaded, $download, 'The interrupted download had already finished.');
                }
            }

            $outcome = $state === EpisodeDownloadState::completed && $this->fileExists($download)
                ? EpisodeDownloadOutcome::redownload
                : EpisodeDownloadOutcome::retried;

            $attempt = $this->requeue($download);
            $this->entityManager->flush();
            $this->dispatch($attempt);

            return new EpisodeDownloadResult($outcome, $download);
        };

        return $wait ? $this->guard->run($operation) : $this->guard->runOrFail($operation);
    }

    /**
     * Stop a download that is queued, waiting for an automatic retry, running or interrupted. Its latest attempt becomes
     * "cancelled" too, so the message of that attempt does nothing when it arrives.
     *
     * The worker that runs it is another process: it sees the state (EpisodeDownloadMessageHandler), stops yt-dlp and
     * deletes the partial files. The download lock stays held until then, so isRunning() stays true.
     *
     * @param bool $wait see processDownloadRequest()
     * @throws DownloadActionException when there is nothing to cancel
     */
    public function cancelDownload(EpisodeDownload $download, bool $wait = true): EpisodeDownloadResult
    {
        $operation = function () use ($download): EpisodeDownloadResult {
            $this->entityManager->refresh($download);
            $state = $download->getState();
            $attempt = $download->getLastAttempt();
            $waitsForRetry = $state?->isError() && $attempt?->getState() === EpisodeDownloadState::created;
            if ($state !== EpisodeDownloadState::created && $state !== EpisodeDownloadState::downloading && !$waitsForRetry) {
                throw new DownloadActionException('The download is not queued nor running: there is nothing to cancel.');
            }

            $running = $this->isRunning($download);
            // A download of the films library waits for as long as its disk is not mounted: it can be cancelled without it
            $reachable = $this->isLibraryReachable($download);
            // Interrupted, but its file is complete (as in retryDownload())
            if ($state === EpisodeDownloadState::downloading && !$running && $reachable && !$download->hasCompletedAttempt() && $this->isFinishedOnDisk($download)) {
                $this->markCompleted($download);
                $this->entityManager->flush();
                return new EpisodeDownloadResult(EpisodeDownloadOutcome::already_downloaded, $download, 'The interrupted download had already finished.');
            }

            $download->setState(EpisodeDownloadState::cancelled);
            $attempt?->setState(EpisodeDownloadState::cancelled);
            if (!$running) {
                $attempt?->setCompleted(new \DateTime());
            }
            $this->entityManager->flush();
            if (!$running && $reachable) {
                $this->discardPartials($download);
            }
            $this->logger->info('Cancelled download #{id}', ['id' => $download->getId(), 'running' => $running]);

            return new EpisodeDownloadResult(EpisodeDownloadOutcome::cancelled, $download);
        };

        return $wait ? $this->guard->run($operation) : $this->guard->runOrFail($operation);
    }

    /**
     * Accept a download refused because its series followed another provider: from now on the series follows
     * the provider of this download (the most recently accepted one).
     *
     * @param bool $wait see processDownloadRequest()
     * @throws DownloadActionException when the download is not a provider rejection, or the episode is already
     *         queued or downloaded with the other provider, or its file name belongs to another download
     */
    public function switchProvider(EpisodeDownload $download, bool $wait = true): EpisodeDownloadResult
    {
        $operation = function () use ($download): EpisodeDownloadResult {
            $this->entityManager->refresh($download);

            if ($download->getState() !== EpisodeDownloadState::rejected_provider) {
                throw new DownloadActionException('Only downloads refused because of the provider can switch it.');
            }

            $trigger = $this->triggerIdentifier($download);
            if ($trigger === null) {
                throw new DownloadActionException('The download has no trigger tracker.');
            }

            $pageNumbers = $this->episodeCalculator->parseEpisodes($download->getOriginalEpisode());
            $toRetire = [];
            foreach ($this->downloadRepository->findSeriesDownloads($trigger->getTracker(), $trigger->getTrackerId()) as $other) {
                if ($other === $download || $other->getState()?->isRejected()
                    || !$this->sameEpisodeNumbers($other->getOriginalEpisode(), $download->getOriginalEpisode(), $pageNumbers)) {
                    continue;
                }
                // A failed or interrupted download of the old provider gives way to this one
                if ($this->isRetirable($other)) {
                    $toRetire[] = $other;
                    continue;
                }
                throw new DownloadActionException(sprintf(
                    'Episode %s is already %s with %s (download #%d).',
                    $download->getOriginalEpisode(),
                    match ($other->getState()) {
                        EpisodeDownloadState::completed => 'downloaded',
                        EpisodeDownloadState::downloading => 'being downloaded',
                        // Not retired above: its worker is still stopping, or the file of an older download is on disk
                        EpisodeDownloadState::cancelled => $this->fileExists($other) ? 'downloaded' : 'being downloaded',
                        default => 'queued',
                    },
                    $other->getProvider(),
                    $other->getId(),
                ));
            }

            $owner = $this->assignFolderAndFile($download, $trigger, $download->getOriginalFile());
            if ($owner !== null) {
                throw new DownloadActionException($this->collisionMessage($owner));
            }

            foreach ($toRetire as $other) {
                $this->retire($other, $download->getProvider());
            }
            // Reported on the result below, not through the per-episode list of processScraped()
            $this->retiredByEpisode = [];

            $download->setAcceptedAt(new \DateTime());
            $attempt = $this->requeue($download);
            $this->entityManager->flush();
            $this->dispatch($attempt);

            return new EpisodeDownloadResult(EpisodeDownloadOutcome::created, $download, retired: $toRetire);
        };

        return $wait ? $this->guard->run($operation) : $this->guard->runOrFail($operation);
    }

    /**
     * Set folder, numbering and file name of a download from its season folder (read fresh) and $originalFile.
     * Must be called holding the guard.
     *
     * @return EpisodeDownload|null the download that already owns the computed file, if any (nothing is changed then)
     * @throws InvalidEpisodeNumberException
     */
    public function assignFolderAndFile(EpisodeDownload $download, ?TrackerIdentifier $trigger, ?string $originalFile): ?EpisodeDownload
    {
        $seasonFolder = $this->folderResolver->resolveSeasonFolder($trigger);
        // Without season folder: the temp folder, in the series library
        $library = $seasonFolder?->getLibrary() ?? Library::series;
        $folder = $seasonFolder?->getFolder() ?? $this->folderResolver->getFallbackFolder();
        $part = $seasonFolder !== null && $trigger !== null && $seasonFolder->namesParts() ? $this->partOf($download, $trigger) : null;
        $numbering = $this->episodeCalculator->compute($download->getOriginalEpisode(), $originalFile, $seasonFolder?->getEpisodeOffset() ?? 0, $part);

        if ($numbering->getFile() !== null) {
            $owner = $this->findFileOwner($library, $folder, $numbering->getFile(), $download);
            if ($part !== null && ($owner === null
                ? $this->animeStorage->of($library)->fileExists(Path::join($folder, $numbering->getFile()))
                : $this->isOfSeries($owner, $trigger))) {
                // An earlier part arriving after a later one: its part name is still the later part's. Or a file without
                // record has that name (a part whose record was deleted): yt-dlp would keep it as this part. It keeps its
                // provider name; applying the season folder again renumbers every part (its preview shows it)
                $numbering = $this->episodeCalculator->compute($download->getOriginalEpisode(), $originalFile, 0);
                $owner = $numbering->getFile() === null ? null : $this->findFileOwner($library, $folder, $numbering->getFile(), $download);
            }
            if ($owner !== null) {
                return $owner;
            }
        }

        $download->setLibrary($library)
            ->setFolder($folder)
            ->setOriginalFile($originalFile)
            ->setFile($numbering->getFile())
            ->setEpisode($numbering->getEpisode())
            ->setEpisodes($numbering->getNumbers());

        return null;
    }

    /**
     * The part number of a download of a film in parts: its position among the accepted downloads of the series not
     * marked as removed (the ones of this batch included) by provider episode number, as the season folder preview,
     * the library check and the relink number them (EpisodeNumberCalculator::partNumbers()): equal episodes keep the
     * order of the records (by id, then the new ones of this batch, then this download when it is new). Null when one
     * of them is not a number: the film cannot be numbered, every part keeps its provider name.
     */
    private function partOf(EpisodeDownload $download, TrackerIdentifier $trigger): ?int
    {
        $episodes = [];
        $series = [
            ...$this->downloadRepository->findSeriesDownloads($trigger->getTracker(), $trigger->getTrackerId()),
            ...($this->batch[$this->seriesKey($download->getProvider(), $download->getEpisodeUrl(), $trigger)] ?? []),
        ];
        foreach ($series as $index => $other) {
            $self = $other === $download || ($download->getId() !== null && $other->getId() === $download->getId());
            if ($self) {
                $episodes['self'] = $download->getOriginalEpisode();
            } elseif (!$other->getState()?->isRejected() && $other->getRemovedAt() === null) {
                $episodes['other' . $index] = $other->getOriginalEpisode();
            }
        }
        // A new download comes after the records
        $episodes['self'] ??= $download->getOriginalEpisode();

        return $this->episodeCalculator->partNumbers($episodes)['self'] ?? null;
    }

    /**
     * Whether $download belongs to the series of the trigger tracker $trigger.
     */
    private function isOfSeries(EpisodeDownload $download, TrackerIdentifier $trigger): bool
    {
        $owner = $download->getTriggerTracker();

        return $owner !== null && $owner->getTracker() === $trigger->getTracker() && $owner->getTrackerId() === $trigger->getTrackerId();
    }

    /**
     * After a failed attempt, create the next automatic retry if the policy allows one. Must be called holding the
     * guard; flush, then dispatch the returned attempt with its delay.
     *
     * @return array{0: EpisodeDownloadAttempt, 1: int}|null the scheduled attempt and its delay in seconds
     */
    public function scheduleAutomaticRetry(EpisodeDownload $download, EpisodeDownloadState $failure): ?array
    {
        $delay = $this->retryPolicy->nextDelay($download, $failure);
        if ($delay === null) {
            return null;
        }

        $attempt = new EpisodeDownloadAttempt()
            ->setState(EpisodeDownloadState::created)
            ->setRetryIndex(($download->getLastAttempt()?->getRetryIndex() ?? 0) + 1)
            ->setScheduledAt(new \DateTime("+$delay seconds"));
        $download->addAttempt($attempt);

        return [$attempt, $delay];
    }

    /**
     * Queue a worker run for $attempt, optionally delayed.
     */
    public function dispatch(EpisodeDownloadAttempt $attempt, int $delaySeconds = 0): void
    {
        $stamps = $delaySeconds > 0 ? [new DelayStamp($delaySeconds * 1000)] : [];
        $this->bus->dispatch(new EpisodeDownloadMessage($attempt->getId()), $stamps);
    }

    /**
     * Whether the final file is on disk and yt-dlp left no partial file (".part", ".ytdl") next to it.
     */
    public function isFinishedOnDisk(EpisodeDownload $download): bool
    {
        if (!$this->fileExists($download)) {
            return false;
        }

        foreach ($this->partialNames($download) as $name) {
            if ($this->animeStorage->of($download->getLibrary())->fileExists(Path::join($download->getFolder(), $name))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Names of the partial files a download may leave next to its file: yt-dlp ".part"/".ytdl", and the temporary
     * file of a redownload (REDOWNLOAD_PREFIX) with its own ".part".
     *
     * @return list<string>
     */
    public function partialNames(EpisodeDownload $download): array
    {
        return self::partialNamesOf((int) $download->getId(), (string) $download->getFile());
    }

    /**
     * partialNames() of the download $id whose file is $file (for callers that only have the values).
     *
     * @return list<string>
     */
    public static function partialNamesOf(int $id, string $file): array
    {
        $redownload = self::redownloadNameOf($id, $file);

        return [$file . '.part', $file . '.ytdl', $redownload, $redownload . '.part', $redownload . '.ytdl'];
    }

    /**
     * Temporary name used when a completed download is downloaded again: the old file stays until the new one is
     * complete.
     */
    public static function redownloadName(EpisodeDownload $download): string
    {
        return self::redownloadNameOf((int) $download->getId(), (string) $download->getFile());
    }

    public static function redownloadNameOf(int $id, string $file): string
    {
        return self::REDOWNLOAD_PREFIX . $id . '-' . $file;
    }

    /**
     * Delete the partial files of a download (not running), with the fragments of a fragmented one and the description
     * (".info.json") that the yt-dlp wrapper removes only at the end of a run. Used when its page changes (resuming a
     * partial file of another page would splice two different files), when it is cancelled and when its record is deleted.
     * The files named after its file stay when another download with the same file is running: they are the ones it
     * writes. Must be called holding the guard.
     */
    public function discardPartials(EpisodeDownload $download): void
    {
        if ($this->dryRun || $download->getFolder() === null || $download->getFile() === null) {
            return;
        }
        // The names of partialNames(), and what yt-dlp writes after them (".part-Frag<N>")
        $prefixes = [self::REDOWNLOAD_PREFIX . $download->getId() . '-'];
        $sameFile = $this->downloadRepository->findByFolderAndFile($download->getLibrary(), $download->getFolder(), $download->getFile());
        if (!array_any($sameFile, fn(EpisodeDownload $other): bool => $other !== $download && $this->isRunning($other))) {
            array_push($prefixes, $download->getFile() . '.part', $download->getFile() . '.ytdl', pathinfo($download->getFile(), \PATHINFO_FILENAME) . '.info.json');
        }
        $storage = $this->animeStorage->of($download->getLibrary());
        foreach ($storage->listContents($download->getFolder())->toArray() as $entry) {
            if ($entry->isFile() && array_any($prefixes, static fn(string $prefix): bool => str_starts_with(basename($entry->path()), $prefix))) {
                $storage->delete($entry->path());
                $this->logger->info("Deleted partial file {path} of download #{id}", ['path' => '/' . $entry->path(), 'id' => $download->getId()]);
            }
        }
    }

    /**
     * Whether a "downloading" download is really running, or a "cancelled" one is still being stopped. Must be called
     * holding the guard.
     *
     * Running = some process holds its download lock. An attempt with no worker was started by a worker older than the
     * download lock (the run in progress during the deploy that introduced it): it counts as running for
     * LEGACY_RUN_SECONDS after its start, since its lock cannot be checked.
     */
    public function isRunning(EpisodeDownload $download): bool
    {
        $state = $download->getState();
        if ($state !== EpisodeDownloadState::downloading && $state !== EpisodeDownloadState::cancelled) {
            return false;
        }
        if ($this->guard->isDownloadRunning($download->getId())) {
            return true;
        }
        if ($state === EpisodeDownloadState::cancelled) {
            return false;
        }

        $attempt = $download->getLastAttempt();
        $started = $attempt?->getStarted() ?? $download->getStarted();

        return $attempt?->getWorker() === null
            && $started !== null
            && $started > new \DateTime('-' . self::LEGACY_RUN_SECONDS . ' seconds');
    }

    public function fileExists(EpisodeDownload $download): bool
    {
        if ($download->getFolder() === null || $download->getFile() === null) {
            return false;
        }

        return $this->animeStorage->of($download->getLibrary())->fileExists(Path::join($download->getFolder(), $download->getFile()));
    }

    private function isLibraryReachable(EpisodeDownload $download): bool
    {
        try {
            $this->animeStorage->of($download->getLibrary());
        } catch (LibraryUnavailableException) {
            return false;
        }

        return true;
    }

    /**
     * Record a download as completed (its file is on disk). A removed mark (library check) is cleared: the file is back.
     */
    public function markCompleted(EpisodeDownload $download): void
    {
        $now = new \DateTime();
        $download->setState(EpisodeDownloadState::completed)->setCompleted($now)->setRemovedAt(null);
        $download->getLastAttempt()?->setState(EpisodeDownloadState::completed)->setCompleted($now);
    }

    public function triggerIdentifier(EpisodeDownload $download): ?TrackerIdentifier
    {
        $trigger = $download->getTriggerTracker();

        return $trigger ? TrackerIdentifier::from($trigger->getTracker(), $trigger->getTrackerId()) : null;
    }

    /**
     * @param ScrapedEpisode[] $scrapedDtos
     * @return list<EpisodeDownloadResult>
     */
    private function processScraped(EpisodeDownloadRequest $downloadReq, array $scrapedDtos): array
    {
        $this->batch = [];
        $this->dryRun = !$downloadReq->isSave();
        $this->automatic = !$downloadReq->isManual();
        $results = [];
        $toDispatch = [];
        $noSeasonFolderByAnime = [];

        try {
            foreach ($scrapedDtos as $dto) {
                // A choice of episodes is applied by the providers before resolving links; checked again here for any
                // provider that would return more
                if (!$downloadReq->wantsEpisode((string) $dto->getEpisodeUrl())) {
                    continue;
                }

                // Trigger tracker: an id found in a cached list, or simply the first one without the filter
                $trigger = $downloadReq->isFilter()
                    ? $this->chooseTrigger($this->trackerLocator->ensureAnimeInList($dto))
                    : $dto->getFirstTracker();
                if ($this->automatic && $this->wasDeleted($dto, $trigger)) {
                    $this->logger->info('Skipping {url}: an admin deleted its download', ['url' => $dto->getEpisodeUrl()]);
                    continue;
                }
                if ($this->automatic && $downloadReq->isFilter()) {
                    $this->automaticFilter->check($dto);
                    $this->checkMainProvider((string) $dto->getProvider());
                }

                $this->retiredByEpisode = [];
                [$result, $dispatch] = $this->processEpisode($dto, $trigger);
                // Which provider episode the result is about, what it retired and, for an episode that gets a file,
                // whether that file goes to the temp folder (one season folder lookup per anime of the page)
                $noSeasonFolder = null;
                if ($trigger !== null && $result->getOutcome()->writesFile()) {
                    $noSeasonFolder = $noSeasonFolderByAnime[$trigger->getTracker() . ':' . $trigger->getTrackerId()]
                        ??= $this->folderResolver->resolveSeasonFolder($trigger) === null;
                }
                $results[] = $result->withEpisode($dto, $this->retiredByEpisode, $noSeasonFolder);
                if ($dispatch !== null) {
                    $toDispatch[] = $dispatch;
                }
            }

            if (!$downloadReq->isSave()) {
                return $results;
            }

            $this->entityManager->flush();
        } finally {
            $this->batch = [];
            $this->dryRun = false;
            $this->automatic = false;
            $this->retiredByEpisode = [];
        }

        foreach ($toDispatch as [$attempt, $delay]) {
            $this->dispatch($attempt, $delay ?? $downloadReq->getDelay());
        }

        return $results;
    }

    /**
     * Automatic downloads come from the main provider only: the external program sends the pages of its site also when
     * another provider is the main one.
     *
     * @throws AutomaticDownloadRefusedException
     */
    private function checkMainProvider(string $providerName): void
    {
        $mainProvider = $this->settings->mainProvider();
        if ($providerName !== $mainProvider) {
            throw AutomaticDownloadRefusedException::provider($providerName, $mainProvider);
        }
    }

    /**
     * The trigger tracker among the ids of an anime found in the cached lists: the one its series already uses (it has a
     * season folder or an accepted download), else the first one. A list may get the anime after another one started
     * the series: the next episodes must not move to it.
     *
     * @param non-empty-list<TrackerIdentifier> $listed
     */
    private function chooseTrigger(array $listed): TrackerIdentifier
    {
        if (count($listed) === 1) {
            return $listed[0];
        }

        return array_find($listed, fn(TrackerIdentifier $id): bool => $this->folderResolver->resolveSeasonFolder($id) !== null
            || $this->downloadRepository->findLatestAccepted($id->getTracker(), $id->getTrackerId()) !== null) ?? $listed[0];
    }

    /**
     * Decide what to do with one scraped episode. Must be called holding the guard.
     *
     * @return array{0: EpisodeDownloadResult, 1: array{0: EpisodeDownloadAttempt, 1: ?int}|null} the result and the
     *         attempt to dispatch with its delay (null delay = the request delay)
     */
    private function processEpisode(ScrapedEpisode $dto, ?TrackerIdentifier $trigger): array
    {
        $seriesDownloads = $this->seriesDownloads($dto, $trigger);
        $accepted = array_values(array_filter($seriesDownloads, static fn(EpisodeDownload $d) => !$d->getState()?->isRejected()));

        // 1. One provider per series: the provider of the most recently accepted download. An automatic download moves the
        // series to the main provider, or a series that follows another one would get no new episodes
        $seriesProvider = $this->seriesProvider($accepted);
        $moves = $this->automatic && $dto->getProvider() === $this->settings->mainProvider();
        if ($seriesProvider !== null && $seriesProvider !== $dto->getProvider() && !$moves) {
            $this->logger->warning('Episode {episode} of {url} refused: the series follows {provider}', [
                'episode' => $dto->getEpisodeNumber(),
                'url' => $dto->getEpisodeUrl(),
                'provider' => $seriesProvider,
            ]);

            return [$this->reject($dto, $trigger, $seriesDownloads, EpisodeDownloadState::rejected_provider, sprintf(
                'The series follows %s: use "Switch provider and download" to follow %s instead.',
                $seriesProvider,
                $dto->getProvider(),
            )), null];
        }

        // 2. The same episode of the same provider is never recorded twice: retry the existing download
        $pageNumbers = $this->episodeCalculator->parseEpisodes($dto->getEpisodeNumber());
        $existing = $this->findSameEpisode($accepted, $dto, $trigger);
        if ($existing !== null) {
            return $this->processExisting($existing, $dto, $trigger);
        }

        // 3. The series switched provider: the episode may exist with the provider it left
        if ($trigger !== null) {
            $ofTheOldProvider = $this->ofOtherProviders($accepted, $dto, $pageNumbers);
            if ($this->automatic) {
                // What an admin stopped is not replaced. Before the loop below: it retires the other downloads of the episode
                foreach ($ofTheOldProvider as $existing) {
                    $stopped = $this->isOtherLanguage($existing, $dto) ? null : $this->stoppedOnPurpose($existing);
                    if ($stopped !== null) {
                        return [$stopped, null];
                    }
                }
            }
            foreach ($ofTheOldProvider as $existing) {
                if ($this->isRetirable($existing)) {
                    // Failed or interrupted with the old provider: this one takes its place
                    $this->retire($existing, $dto->getProvider());
                    continue;
                }
                $outcome = match (true) {
                    $existing->getState() === EpisodeDownloadState::downloading => EpisodeDownloadOutcome::in_progress,
                    $existing->getState() === EpisodeDownloadState::completed, $this->fileExists($existing) => EpisodeDownloadOutcome::already_downloaded,
                    // Its worker is still stopping (otherwise it is retired above)
                    $existing->getState() === EpisodeDownloadState::cancelled => EpisodeDownloadOutcome::in_progress,
                    default => EpisodeDownloadOutcome::already_queued,
                };
                return [new EpisodeDownloadResult($outcome, $existing, sprintf('Already handled with %s (download #%d).', $existing->getProvider(), $existing->getId())), null];
            }

            // 4. A refused download of this episode, now that the series follows its provider: accept it
            foreach ($seriesDownloads as $existing) {
                if ($existing->getState() === EpisodeDownloadState::rejected_provider
                    && $existing->getProvider() === $dto->getProvider()
                    && $this->sameEpisodeNumbers($existing->getOriginalEpisode(), $dto->getEpisodeNumber(), $pageNumbers)) {
                    return $this->accept($existing, $dto, $trigger, $seriesDownloads);
                }
            }
        }

        // 5. New download
        return $this->create($dto, $trigger, $seriesDownloads);
    }

    /**
     * The accepted download that already is the scraped episode, of the same provider.
     *
     * Same provider episode number is not enough: a provider may split a series on two anime pages whose numbering restarts
     * (part 2, episode 1), so the anime page or the provider file name must match too. An anime page of AnimeUnity has both
     * the subtitled and the dubbed episode: they are different files.
     *
     * @param EpisodeDownload[] $accepted
     */
    private function findSameEpisode(array $accepted, ScrapedEpisode $dto, ?TrackerIdentifier $trigger): ?EpisodeDownload
    {
        $pageNumbers = $this->episodeCalculator->parseEpisodes($dto->getEpisodeNumber());

        return array_find($accepted, fn(EpisodeDownload $existing): bool => $trigger === null
            ? $existing->getEpisodeUrl() === $dto->getEpisodeUrl()
            : $existing->getProvider() === $dto->getProvider()
                && $this->sameEpisodeNumbers($existing->getOriginalEpisode(), $dto->getEpisodeNumber(), $pageNumbers)
                && (($this->animePage($existing->getEpisodeUrl()) === $this->animePage($dto->getEpisodeUrl())
                        && !$this->isOtherLanguage($existing, $dto))
                    || ($dto->getFilename() !== null && $existing->getOriginalFile() === $dto->getFilename())));
    }

    /**
     * Whether an admin deleted the download of this episode (DownloadDeleter) and nobody added it again since, with any
     * provider. The page of the episode is not enough: a republished episode has a new one. With the same provider the anime
     * page must match (see findSameEpisode()), with another one the series. The same episode in another language is another
     * download.
     */
    private function wasDeleted(ScrapedEpisode $dto, ?TrackerIdentifier $trigger): bool
    {
        $accepted = array_filter($this->seriesDownloads($dto, $trigger), static fn(EpisodeDownload $d): bool => !$d->getState()?->isRejected());
        $pageNumbers = $this->episodeCalculator->parseEpisodes($dto->getEpisodeNumber());
        if ($this->findSameEpisode($accepted, $dto, $trigger) !== null
            || array_any($this->ofOtherProviders($accepted, $dto, $pageNumbers), fn(EpisodeDownload $d): bool => !$this->isOtherLanguage($d, $dto))) {
            return false;
        }
        $provider = (string) $dto->getProvider();
        if (array_any(
            $this->releaseRepository->findDeletedEpisodes($provider, $this->animePage($dto->getEpisodeUrl())),
            fn(string $deleted, string $url): bool => $this->sameEpisodeNumbers($deleted, $dto->getEpisodeNumber(), $pageNumbers)
                && !in_array($url, $dto->getOtherLanguageUrls(), true),
        )) {
            return true;
        }

        // A dubbed download is deleted for its provider only (DownloadDeleter)
        return $trigger !== null && !self::isDubbed($dto->getFilename()) && array_any(
            $this->releaseRepository->findDeletedWithOtherProviders($provider, $trigger),
            fn(string $deleted): bool => $this->sameEpisodeNumbers($deleted, $dto->getEpisodeNumber(), $pageNumbers),
        );
    }

    /**
     * The downloads of the scraped episode made with another provider, in any language.
     *
     * @param EpisodeDownload[] $accepted
     * @param list<int|float> $pageNumbers see sameEpisodeNumbers()
     * @return EpisodeDownload[]
     */
    private function ofOtherProviders(array $accepted, ScrapedEpisode $dto, array $pageNumbers): array
    {
        return array_filter($accepted, fn(EpisodeDownload $d): bool => $d->getProvider() !== $dto->getProvider()
            && $this->sameEpisodeNumbers($d->getOriginalEpisode(), $dto->getEpisodeNumber(), $pageNumbers));
    }

    /**
     * Accept a download refused for its provider when its series now follows that provider.
     *
     * @param EpisodeDownload[] $seriesDownloads
     * @return array{0: EpisodeDownloadResult, 1: array{0: EpisodeDownloadAttempt, 1: ?int}|null}
     */
    private function accept(EpisodeDownload $download, ScrapedEpisode $dto, TrackerIdentifier $trigger, array $seriesDownloads): array
    {
        $download->setEpisodeUrl($dto->getEpisodeUrl())
            ->setDownloadUrl($dto->getDownloadUrl())
            ->setOriginalEpisode($dto->getEpisodeNumber());

        $owner = $this->assignFolderAndFile($download, $trigger, $dto->getFilename() ?? $download->getOriginalFile());
        if ($owner !== null) {
            return [new EpisodeDownloadResult(EpisodeDownloadOutcome::rejected_collision, $download, $this->collisionMessage($owner)), null];
        }

        $download->setAcceptedAt(new \DateTime());

        return [new EpisodeDownloadResult(EpisodeDownloadOutcome::created, $download), [$this->requeue($download), null]];
    }

    /**
     * Whether a download of the provider a series left can give way to the new provider: failed, waiting for its
     * link, cancelled, or interrupted (not running).
     */
    private function isRetirable(EpisodeDownload $download): bool
    {
        // A complete file on disk (e.g. a failed redownload of a completed episode) is never given up
        if ($this->fileExists($download)) {
            return false;
        }

        return $download->getState()?->isError()
            || (in_array($download->getState(), [EpisodeDownloadState::downloading, EpisodeDownloadState::cancelled], true) && !$this->isRunning($download));
    }

    /**
     * Refuse a download of the provider its series left: its pending automatic retry becomes stale and its partial
     * files are deleted. Must be called holding the guard.
     */
    private function retire(EpisodeDownload $download, string $newProvider): void
    {
        $this->retiredByEpisode[] = $download;
        $this->discardPartials($download);
        // Like every refused download, it takes no part in file operations any more
        $download->setState(EpisodeDownloadState::rejected_provider)->setAcceptedAt(null)->setFolder(null)->setFile(null);
        $download->addAttempt(new EpisodeDownloadAttempt()
            ->setState(EpisodeDownloadState::rejected_provider)
            ->setErrorMessage(sprintf('The series now follows %s.', $newProvider))
            ->setCompleted(new \DateTime()));
    }

    /**
     * Anime part of an episode page URL ("/play/<anime>.<id>/<episode>" -> "/play/<anime>.<id>").
     */
    private function animePage(?string $episodeUrl): string
    {
        return dirname((string) $episodeUrl);
    }

    /**
     * Whether a download has the scraped episode in another language (one subtitled, the other dubbed).
     *
     * The page tells the pages of the other languages. The file names ("Show_Ep_01_SUB_ITA.mp4", "Show_Ep_01_ITA.mp4") are
     * for a download whose page the site has replaced since; false when one of them is unknown.
     */
    private function isOtherLanguage(EpisodeDownload $existing, ScrapedEpisode $dto): bool
    {
        if ($existing->getEpisodeUrl() === $dto->getEpisodeUrl()) {
            return false;
        }
        if (in_array($existing->getEpisodeUrl(), $dto->getOtherLanguageUrls(), true)) {
            return true;
        }
        $file = $existing->getOriginalFile();
        $otherFile = $dto->getFilename();

        return $file !== null && $otherFile !== null && self::isDubbed($file) !== self::isDubbed($otherFile);
    }

    /**
     * Whether a provider file is the one of the dubbed episode; false when its name is unknown.
     */
    public static function isDubbed(?string $originalFile): bool
    {
        return $originalFile !== null && !str_contains($originalFile, '_SUB_');
    }

    /**
     * The answer for a download that must not be queued again because an admin stopped it, null for the others: a cancelled
     * one when nobody asks for the episode now, and one marked as removed in the library check (its file is gone on purpose).
     */
    private function stoppedOnPurpose(EpisodeDownload $download): ?EpisodeDownloadResult
    {
        $state = $download->getState();
        if ($this->automatic && $state === EpisodeDownloadState::cancelled && !$this->isRunning($download)) {
            return new EpisodeDownloadResult(EpisodeDownloadOutcome::cancelled, $download);
        }
        // Not while a redownload is queued or running (created, downloading), nor when its file is back on disk (a stale
        // mark): the normal rules apply
        if ($download->getRemovedAt() !== null && !$this->fileExists($download)
            && ($state === EpisodeDownloadState::completed || $state === EpisodeDownloadState::cancelled || $state?->isError())) {
            return new EpisodeDownloadResult(EpisodeDownloadOutcome::already_downloaded, $download, 'Marked as removed in the library check: use "Redownload" there to download it again.');
        }

        return null;
    }

    /**
     * The same episode arrived again (manual add, or a republication with a new page URL).
     *
     * @return array{0: EpisodeDownloadResult, 1: array{0: EpisodeDownloadAttempt, 1: ?int}|null}
     */
    private function processExisting(EpisodeDownload $existing, ScrapedEpisode $dto, ?TrackerIdentifier $trigger): array
    {
        $samePage = $existing->getEpisodeUrl() === $dto->getEpisodeUrl();

        // The same episode arriving again only refreshes the page, so that a later "Retry" or "Redownload" uses the newest one
        $stopped = $this->stoppedOnPurpose($existing);
        if ($stopped !== null) {
            if (!$samePage) {
                $this->discardPartials($existing);
            }
            $existing->setEpisodeUrl($dto->getEpisodeUrl());
            if ($dto->getDownloadUrl() !== null) {
                $existing->setDownloadUrl($dto->getDownloadUrl());
            }

            return [$stopped, null];
        }

        switch ($existing->getState()) {
            case EpisodeDownloadState::downloading:
            case EpisodeDownloadState::cancelled:
                if ($this->isRunning($existing)) {
                    return [new EpisodeDownloadResult(EpisodeDownloadOutcome::in_progress, $existing), null];
                }
                $outcome = EpisodeDownloadOutcome::retried; // interrupted, or cancelled and asked again
                break;
            case EpisodeDownloadState::created:
                if ($samePage) {
                    return [new EpisodeDownloadResult(EpisodeDownloadOutcome::already_queued, $existing), null];
                }
                $outcome = EpisodeDownloadOutcome::retried;
                break;
            case EpisodeDownloadState::completed:
                if ($this->fileExists($existing)) {
                    if ($samePage) {
                        return [new EpisodeDownloadResult(EpisodeDownloadOutcome::already_downloaded, $existing), null];
                    }
                    $outcome = EpisodeDownloadOutcome::redownload; // republished: replace the file
                } else {
                    $outcome = EpisodeDownloadOutcome::retried;
                }
                break;
            default: // error_starting, error_downloading
                $outcome = EpisodeDownloadOutcome::retried;
        }

        // A new page means a new file: its partial files (including a redownload left half done) must not be resumed
        if (!$samePage) {
            $this->discardPartials($existing);
        }

        // The newest page wins; a fresh link from the scrape is kept (the worker renews it anyway on retries)
        $existing->setEpisodeUrl($dto->getEpisodeUrl());
        if ($dto->getDownloadUrl() !== null) {
            $existing->setDownloadUrl($dto->getDownloadUrl());
        }
        // A download recorded without link gets its file name now, if the scrape found it
        if ($existing->getFile() === null && $dto->getFilename() !== null) {
            $owner = $this->assignFolderAndFile($existing, $trigger, $dto->getFilename());
            if ($owner !== null) {
                $message = $this->collisionMessage($owner);
                $existing->setState(EpisodeDownloadState::rejected_collision)->setAcceptedAt(null);
                $existing->addAttempt(new EpisodeDownloadAttempt()
                    ->setState(EpisodeDownloadState::rejected_collision)
                    ->setErrorMessage($message)
                    ->setCompleted(new \DateTime()));

                return [new EpisodeDownloadResult(EpisodeDownloadOutcome::rejected_collision, $existing, $message), null];
            }
        }

        return [new EpisodeDownloadResult($outcome, $existing), [$this->requeue($existing), null]];
    }

    /**
     * @return array{0: EpisodeDownloadResult, 1: array{0: EpisodeDownloadAttempt, 1: ?int}|null}
     */
    /**
     * @param EpisodeDownload[] $seriesDownloads
     */
    private function create(ScrapedEpisode $dto, ?TrackerIdentifier $trigger, array $seriesDownloads): array
    {
        $download = $this->newDownload($dto, $trigger)->setAcceptedAt(new \DateTime());

        $owner = $this->assignFolderAndFile($download, $trigger, $dto->getFilename());
        if ($owner !== null) {
            return [$this->reject($dto, $trigger, $seriesDownloads, EpisodeDownloadState::rejected_collision, $this->collisionMessage($owner)), null];
        }

        // Announced but without a link yet: recorded, and an automatic retry looks for the link later
        if ($dto->getDownloadUrl() === null) {
            $download->setState(EpisodeDownloadState::error_starting);
            $download->addAttempt(new EpisodeDownloadAttempt()
                ->setState(EpisodeDownloadState::error_starting)
                ->setErrorMessage($dto->getLinkError() ?? 'No download link found.'));
            $this->persist($download, $trigger);
            $retry = $this->scheduleAutomaticRetry($download, EpisodeDownloadState::error_starting);

            return [
                new EpisodeDownloadResult(EpisodeDownloadOutcome::waiting_link, $download, $dto->getLinkError()),
                $retry,
            ];
        }

        $attempt = new EpisodeDownloadAttempt()->setState(EpisodeDownloadState::created);
        $download->addAttempt($attempt);
        $this->persist($download, $trigger);

        return [new EpisodeDownloadResult(EpisodeDownloadOutcome::created, $download), [$attempt, null]];
    }

    /**
     * Record a refused download (no folder, no file: it never takes part in file operations).
     *
     * @param EpisodeDownload[] $seriesDownloads
     */
    private function reject(ScrapedEpisode $dto, ?TrackerIdentifier $trigger, array $seriesDownloads, EpisodeDownloadState $state, string $message): EpisodeDownloadResult
    {
        // The same page refused again: keep the existing record
        foreach ($seriesDownloads as $existing) {
            if ($existing->getState() === $state && $existing->getProvider() === $dto->getProvider() && $existing->getEpisodeUrl() === $dto->getEpisodeUrl()) {
                return new EpisodeDownloadResult(EpisodeDownloadOutcome::from($state->value), $existing, $message);
            }
        }

        $download = $this->newDownload($dto, $trigger)
            ->setEpisode($dto->getEpisodeNumber())
            ->setOriginalFile($dto->getFilename())
            ->setState($state);
        $download->addAttempt(new EpisodeDownloadAttempt()->setState($state)->setErrorMessage($message));
        $this->persist($download, $trigger);

        return new EpisodeDownloadResult(EpisodeDownloadOutcome::from($state->value), $download, $message);
    }

    private function collisionMessage(EpisodeDownload $owner): string
    {
        return sprintf('The file %s belongs to download #%d.', $owner->getLibrary()->display($owner->getFolder(), $owner->getFile()), $owner->getId());
    }

    private function newDownload(ScrapedEpisode $dto, ?TrackerIdentifier $trigger): EpisodeDownload
    {
        $download = new EpisodeDownload()
            ->setProvider($dto->getProvider())
            ->setEpisodeUrl($dto->getEpisodeUrl())
            ->setOriginalEpisode($dto->getEpisodeNumber())
            ->setEpisode($dto->getEpisodeNumber())
            ->setDownloadUrl($dto->getDownloadUrl())
            ->setState(EpisodeDownloadState::created);

        // Attach all scraped trackers and mark the matching one as trigger
        foreach ($dto->getTrackers() as $identifier) {
            $download->addTracker(new EpisodeDownloadTracker()
                ->setTracker($identifier->getTracker())
                ->setTrackerId($identifier->getTrackerId())
                ->setIsTrigger($identifier->same($trigger))
            );
        }

        return $download;
    }

    private function persist(EpisodeDownload $download, ?TrackerIdentifier $trigger): void
    {
        $this->entityManager->persist($download);
        $this->batch[$this->seriesKey($download->getProvider(), $download->getEpisodeUrl(), $trigger)][] = $download;
    }

    /**
     * Reset a download to "queued" with a new attempt (index 0: a manual or request-driven retry).
     */
    private function requeue(EpisodeDownload $download): EpisodeDownloadAttempt
    {
        $download->setState(EpisodeDownloadState::created)->setStarted(null)->setCompleted(null);
        $attempt = new EpisodeDownloadAttempt()->setState(EpisodeDownloadState::created);
        $download->addAttempt($attempt);

        return $attempt;
    }

    /**
     * Downloads of the same series (trigger tracker), or of the same page when there is no trigger tracker,
     * including the ones created earlier in this batch.
     *
     * @return EpisodeDownload[]
     */
    private function seriesDownloads(ScrapedEpisode $dto, ?TrackerIdentifier $trigger): array
    {
        $stored = $trigger !== null
            ? $this->downloadRepository->findSeriesDownloads($trigger->getTracker(), $trigger->getTrackerId())
            : $this->downloadRepository->findByProviderAndEpisodeUrl($dto->getProvider(), $dto->getEpisodeUrl());

        return [...$stored, ...($this->batch[$this->seriesKey($dto->getProvider(), $dto->getEpisodeUrl(), $trigger)] ?? [])];
    }

    private function seriesKey(?string $provider, ?string $episodeUrl, ?TrackerIdentifier $trigger): string
    {
        return $trigger !== null
            ? 'tracker:' . $trigger->getTracker() . ':' . $trigger->getTrackerId()
            : 'page:' . $provider . ':' . $episodeUrl;
    }

    /**
     * @param EpisodeDownload[] $accepted
     */
    private function seriesProvider(array $accepted): ?string
    {
        // Most recent acceptance first (creation time for downloads recorded before acceptance times existed); ties by
        // id, where downloads of this batch (no id yet) are the newest
        $key = static fn(EpisodeDownload $download): array => [
            $download->getAcceptanceTime()?->getTimestamp() ?? 0,
            $download->getId() ?? PHP_INT_MAX,
        ];

        $latest = null;
        foreach ($accepted as $download) {
            if ($latest === null || $key($download) > $key($latest)) {
                $latest = $download;
            }
        }

        return $latest?->getProvider();
    }

    /**
     * Same provider episode: same normalized numbers ("07" = "7", "7-8" = "7_8"), or the same raw text when unparsable.
     *
     * @param list<int|float> $pageNumbers parsed $originalEpisode
     */
    private function sameEpisodeNumbers(?string $episode, ?string $originalEpisode, array $pageNumbers): bool
    {
        if ($pageNumbers === []) {
            return trim((string) $episode) === trim((string) $originalEpisode);
        }

        return $this->episodeCalculator->parseEpisodes($episode) == $pageNumbers;
    }

    /**
     * The non-rejected download (other than $self) that already uses $folder/$file of $library, including this batch.
     */
    private function findFileOwner(Library $library, string $folder, string $file, EpisodeDownload $self): ?EpisodeDownload
    {
        $candidates = $this->downloadRepository->findByFolderAndFile($library, $folder, $file);
        foreach ($this->batch as $downloads) {
            foreach ($downloads as $download) {
                if ($download->getLibrary() === $library && $download->getFolder() === $folder && $download->getFile() === $file) {
                    $candidates[] = $download;
                }
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== $self && !$candidate->getState()?->isRejected()) {
                return $candidate;
            }
        }

        return null;
    }

    private function recordRelease(string $providerName, string $urlPath): void
    {
        $this->entityManager->persist(new EpisodeRelease()->setEpisodeUrl($urlPath)->setProvider($providerName));
        $this->entityManager->flush();
    }
}
