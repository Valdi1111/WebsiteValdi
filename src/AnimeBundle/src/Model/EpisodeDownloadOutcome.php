<?php

namespace App\AnimeBundle\Model;

/**
 * What a download request, a retry, a provider switch or a cancellation did to one episode.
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

    /** Stopped by an admin: its worker stops, no retry follows */
    case cancelled = 'cancelled';

    /** Refused: the series follows another provider */
    case rejected_provider = 'rejected_provider';

    /** Refused: the computed file name belongs to another download */
    case rejected_collision = 'rejected_collision';

    /**
     * Whether a row of the "Add download" preview with this outcome can be chosen for the download: not when nothing
     * would happen (already queued, already downloaded, downloading now; no preview answers "cancelled"). A refused one can: saving it records the
     * refusal, which "Switch provider and download" then starts from.
     */
    public function isSelectable(): bool
    {
        return !in_array($this, [self::already_queued, self::already_downloaded, self::in_progress, self::cancelled], true);
    }

    /**
     * Whether the episode gets a file in the library: queued, waiting for its link, queued again or downloaded again.
     * Only those say whether the file goes to the temp folder (EpisodeDownloadResult::hasNoSeasonFolder()).
     */
    public function writesFile(): bool
    {
        return in_array($this, [self::created, self::waiting_link, self::retried, self::redownload], true);
    }

    /**
     * Whether such a row starts chosen: the episodes that would be queued. A redownload (it replaces a complete file)
     * and a refusal are left to the user.
     */
    public function isSelectedByDefault(): bool
    {
        return in_array($this, [self::created, self::retried, self::waiting_link], true);
    }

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
            self::cancelled => 'Cancelled',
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
