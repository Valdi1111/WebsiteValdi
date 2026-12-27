<?php

namespace App\AnimeBundle\Model;

/**
 * State of an episode download and of each of its attempts (see the bundle README, "States").
 */
enum EpisodeDownloadState: string
{
    /** Queued, not started yet */
    case created = 'created';

    /** The episode page has no download link yet: an automatic retry looks for it later */
    case error_starting = 'error_starting';

    /** A worker holds the download lock and runs yt-dlp; without the lock it is an interrupted download */
    case downloading = 'downloading';

    /** yt-dlp failed */
    case error_downloading = 'error_downloading';

    /** Stopped by an admin: nothing starts it again by itself, "Retry" does */
    case cancelled = 'cancelled';

    /** The file is in place */
    case completed = 'completed';

    /** Refused because the series follows another provider; "switch provider" accepts it */
    case rejected_provider = 'rejected_provider';

    /** Refused because its file name belongs to another download */
    case rejected_collision = 'rejected_collision';

    public function isRejected(): bool
    {
        return $this === self::rejected_provider || $this === self::rejected_collision;
    }

    public function isError(): bool
    {
        return $this === self::error_starting || $this === self::error_downloading;
    }
}
