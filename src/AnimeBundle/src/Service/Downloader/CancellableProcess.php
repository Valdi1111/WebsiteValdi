<?php

namespace App\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Exception\DownloadCancelledException;
use Symfony\Component\Process\Process;

/**
 * A process without time limit that is stopped when $isCancelled says so. It is asked every CHECK_INTERVAL seconds, also
 * while the process prints nothing: Process calls checkTimeout() several times per second while it waits.
 */
final class CancellableProcess extends Process
{
    private const float CHECK_INTERVAL = 2.0;

    /** Seconds the process has to end by itself after SIGINT, then after SIGTERM, before it is killed */
    private const float STOP_TIMEOUT = 2.0;

    /** The value of SIGINT, whose constant needs the pcntl extension */
    private const int SIGNAL_INTERRUPT = 2;

    private float $checkedAt = 0.0;

    /**
     * @param list<string> $command
     * @param \Closure(): bool $isCancelled
     */
    public function __construct(array $command, private readonly \Closure $isCancelled)
    {
        parent::__construct($command, timeout: null);
    }

    /**
     * @throws DownloadCancelledException once the process has been stopped
     */
    public function checkTimeout(): void
    {
        parent::checkTimeout();

        if (microtime(true) - $this->checkedAt < self::CHECK_INTERVAL) {
            return;
        }
        $this->checkedAt = microtime(true);
        if (!($this->isCancelled)()) {
            return;
        }

        // Like Ctrl+C: yt-dlp then also ends the ffmpeg it may have started, which SIGTERM would leave running
        if ($this->isRunning()) {
            $this->signal(self::SIGNAL_INTERRUPT);
        }
        $deadline = microtime(true) + self::STOP_TIMEOUT;
        while ($this->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->stop(self::STOP_TIMEOUT);

        throw new DownloadCancelledException('The download was cancelled.');
    }
}
