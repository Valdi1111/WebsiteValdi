<?php

namespace App\AnimeBundle\Service\Live;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\DownloadProgress;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\CoreBundle\Service\Mercure\QuickHub;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the open Anime pages what happens to the downloads, through private Mercure updates (see the bundle README,
 * "Live downloads"):
 * - {type: "changed", ids} on AnimeTopics::DOWNLOADS: these downloads changed, read them again. One update per batch
 *   (a season folder operation renumbering 50 downloads sends one), collected by DownloadChangeCollector;
 * - {type: "progress", id, …DownloadProgress} on AnimeTopics::DOWNLOADS: the yt-dlp progress of a running download, at
 *   most once per PROGRESS_INTERVAL per download;
 * - {type: "failed", id, …} on AnimeTopics::DOWNLOAD_FAILURES: a download gave up (no automatic retry left).
 *
 * "changed" and "failed" are collected while the work runs and published only once it is committed and the library
 * guard is free: in a web request at kernel.terminate (after the response is sent), in a console command or a worker
 * when the guard is released (DownloadLiveListener). The progress is published at once, by the worker, outside the
 * guard.
 *
 * A hub that is down or slow never fails anything: QuickHub gives up after a few seconds, and every error is caught
 * and logged. Only the progress, published often from inside the yt-dlp run, is ever skipped on purpose:
 * - after FAILURES_BEFORE_PAUSE progress errors in a row, no progress for PAUSE_SECONDS;
 * - a progress publish slower than SLOW_PUBLISH_SECONDS (a hub that answers, but slowly) skips the progress for
 *   SLOW_PAUSE_SECONDS, so the worker does not spend its time publishing while yt-dlp waits.
 * "changed" and "failed" are always tried: they are few, and a lost one would leave a row or a notification wrong.
 *
 * Not a readonly class: it keeps the pending events and the pause of the current process.
 */
class DownloadEventPublisher
{
    public const float PROGRESS_INTERVAL = 1.0;
    public const int FAILURES_BEFORE_PAUSE = 3;
    public const int PAUSE_SECONDS = 60;
    public const float SLOW_PUBLISH_SECONDS = 1.0;
    public const int SLOW_PAUSE_SECONDS = 10;

    /** @var array<int, true> downloads changed since the last publish */
    private array $changed = [];

    /** @var list<array<string, mixed>> failures to publish */
    private array $failures = [];

    /** @var array<int, float> when the progress of each download was last published (microtime) */
    private array $progressAt = [];

    /** Progress errors in a row, and until when the progress is skipped */
    private int $progressErrors = 0;
    private float $progressPausedUntil = 0.0;

    public function __construct(
        // Short timeouts: a hub that hangs must not hold the request or the worker
        #[Autowire(service: QuickHub::class)]
        private readonly HubInterface        $hub,
        private readonly ListAnimeRepository $listAnimeRepository,
        private readonly RequestStack        $requestStack,
        #[Target('anime.episode_downloader')]
        private readonly ?LoggerInterface    $logger = null,
    ) {
    }

    /**
     * Downloads changed (collected by DownloadChangeCollector after a successful flush).
     *
     * @param list<int> $ids
     */
    public function downloadsChanged(array $ids): void
    {
        foreach ($ids as $id) {
            $this->changed[$id] = true;
        }
    }

    /**
     * A download gave up: call it once the failure is saved (after the flush).
     */
    public function downloadFailed(EpisodeDownload $download, string $error): void
    {
        try {
            $trigger = $download->getTriggerTracker();
            $title = $trigger === null ? null
                : $this->listAnimeRepository->findOneBy(['id' => $trigger->getTrackerId(), 'tracker' => $trigger->getTracker()])?->getTitle();
            $this->failures[] = [
                'type' => 'failed',
                'id' => $download->getId(),
                'state' => $download->getState()?->value,
                'episode' => $download->getEpisode(),
                'file' => $download->getFile(),
                'title' => $title,
                'error' => mb_substr($error, 0, 300),
            ];
        } catch (\Throwable $e) {
            $this->logger?->warning('The failure of download #{id} could not be queued for the pages: {error}', ['id' => $download->getId(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * Publish the progress of a running download, at most once per PROGRESS_INTERVAL (the last line of a download is
     * always sent). Called by the worker, outside the guard.
     *
     * @return bool whether it was published (the worker logs only those, so the log follows the same pace)
     */
    public function publishProgress(int $downloadId, DownloadProgress $progress): bool
    {
        $now = microtime(true);
        if (!$progress->finished && $now - ($this->progressAt[$downloadId] ?? 0.0) < self::PROGRESS_INTERVAL) {
            return false;
        }
        $this->progressAt[$downloadId] = $now;
        if ($now < $this->progressPausedUntil) {
            // Not published, but the worker logs it all the same
            return true;
        }

        $ok = $this->publish(AnimeTopics::DOWNLOADS, ['type' => 'progress', 'id' => $downloadId, ...$progress->toArray()]);
        $took = microtime(true) - $now;
        if ($ok) {
            $this->progressErrors = 0;
            if ($took > self::SLOW_PUBLISH_SECONDS) {
                $this->progressPausedUntil = microtime(true) + self::SLOW_PAUSE_SECONDS;
            }
        } elseif (++$this->progressErrors >= self::FAILURES_BEFORE_PAUSE) {
            $this->progressErrors = 0;
            $this->progressPausedUntil = microtime(true) + self::PAUSE_SECONDS;
        }

        return true;
    }

    /**
     * Publish the pending events now, unless this is a web request: then kernel.terminate does it, once the response
     * is sent (a hub that hangs must not delay the answer). Called when the library guard is released.
     */
    public function publishPendingUnlessInRequest(): void
    {
        if ($this->requestStack->getMainRequest() === null) {
            $this->publishPending();
        }
    }

    /**
     * Publish the pending events: one "changed" with every download, then each failure.
     */
    public function publishPending(): void
    {
        $ids = array_keys($this->changed);
        $failures = $this->failures;
        $this->changed = [];
        $this->failures = [];

        if ($ids !== []) {
            sort($ids);
            $this->publish(AnimeTopics::DOWNLOADS, ['type' => 'changed', 'ids' => $ids]);
        }
        foreach ($failures as $failure) {
            $this->publish(AnimeTopics::DOWNLOAD_FAILURES, $failure);
        }
    }

    /**
     * Whether events wait to be published (tests and the listeners)
     */
    public function hasPending(): bool
    {
        return $this->changed !== [] || $this->failures !== [];
    }

    /**
     * @param array<string, mixed> $data
     * @return bool whether the hub took it
     */
    private function publish(string $topic, array $data): bool
    {
        try {
            $this->hub->publish(new Update($topic, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), true));

            return true;
        } catch (\Throwable $e) {
            $this->logger?->warning('A live download update could not be published: {error}', ['error' => $e->getMessage(), 'type' => $data['type'] ?? null]);

            return false;
        }
    }
}
