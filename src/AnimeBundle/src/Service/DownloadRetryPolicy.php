<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\EpisodeDownloadState;

/**
 * Delays of the automatic retries (see the bundle README, "Automatic retries").
 *
 * A streak is the run of the latest attempts that failed the same way, back to the first attempt or a manual retry
 * (retry index 0). Each failure kind has its own schedule; a different failure starts a new streak.
 */
readonly class DownloadRetryPolicy
{
    /** yt-dlp failures: 3 retries after 5, 15 and 45 minutes */
    public const array DOWNLOAD_DELAYS = [300, 900, 2700];

    /** Missing download link: one retry per hour for 24 hours */
    public const int LINK_DELAY = 3600;
    public const int LINK_RETRIES = 24;

    /** Safety stop for streaks that keep alternating between failure kinds */
    public const int MAX_AUTOMATIC_IN_A_ROW = 30;

    /**
     * Delay in seconds of the next automatic retry after the last attempt failed with $failure, or null to stop.
     */
    public function nextDelay(EpisodeDownload $download, EpisodeDownloadState $failure): ?int
    {
        $attempts = array_reverse($download->getAttempts()->toArray());
        if ($attempts === [] || $attempts[0]->getRetryIndex() >= self::MAX_AUTOMATIC_IN_A_ROW) {
            return null;
        }

        $failures = 0;
        foreach ($attempts as $attempt) {
            if ($attempt->getState() !== $failure) {
                break;
            }
            $failures++;
            if ($attempt->getRetryIndex() === 0) {
                break;
            }
        }
        $retriesDone = max(0, $failures - 1);

        $delays = match ($failure) {
            EpisodeDownloadState::error_starting => array_fill(0, self::LINK_RETRIES, self::LINK_DELAY),
            EpisodeDownloadState::error_downloading => self::DOWNLOAD_DELAYS,
            default => [],
        };

        return $delays[$retriesDone] ?? null;
    }
}
