<?php

namespace App\AnimeBundle\Model;

/**
 * What a download request, a retry or a provider switch did to one episode.
 */
enum EpisodeDownloadOutcome: string
{
    /** New download queued */
    case created = 'created';

    /** New download recorded without a link yet (error_starting): an automatic retry looks for it */
    case waiting_link = 'waiting_link';

    /** Existing download queued again (failed, interrupted, still queued with an older page, or file missing) */
    case retried = 'retried';

    /** Completed download queued again because the provider republished the episode: the file is replaced */
    case redownload = 'redownload';

    /** Already queued with the same page: nothing done */
    case already_queued = 'already_queued';

    /** Already downloaded with the same page: nothing done */
    case already_downloaded = 'already_downloaded';

    /** A worker is downloading it right now: nothing done */
    case in_progress = 'in_progress';

    /** Refused: the series follows another provider */
    case rejected_provider = 'rejected_provider';

    /** Refused: the computed file name belongs to another download */
    case rejected_collision = 'rejected_collision';

    /** Short English label, as the site shows it */
    public function label(): string
    {
        return match ($this) {
            self::created => 'Queued',
            self::waiting_link => 'Waiting for link',
            self::retried => 'Queued again',
            self::redownload => 'Downloading again (file replaced)',
            self::already_queued => 'Already queued',
            self::already_downloaded => 'Already downloaded',
            self::in_progress => 'Downloading right now',
            self::rejected_provider => 'Refused (other provider)',
            self::rejected_collision => 'Refused (file name taken)',
        };
    }

    /** Whether the outcome queued a worker run */
    public function isQueued(): bool
    {
        return $this === self::created || $this === self::retried || $this === self::redownload;
    }
}
