<?php

namespace App\AnimeBundle\Model\SeasonGaps;

/**
 * Why an episode between the first and the last known one of a season folder is not available (see SeasonGaps).
 *
 * The cases are in the order they win when several downloads have the same episode: a queued one says more than a
 * failed one, and any download says more than a removed mark.
 */
enum MissingReason: string
{
    /** Queued or being downloaded (or interrupted): not available yet, but nothing to do. Not a hole */
    case in_progress = 'in_progress';
    /** The download gave up or waits for an automatic retry: "Retry" */
    case failed = 'failed';
    /** Downloaded, but its file is not in the folder (or only pieces of it are): "Redownload". Needs the disk */
    case file_missing = 'file_missing';
    /** Marked as removed in the library check: gone on purpose. Not a hole, never proposed */
    case removed = 'removed';
    /** No download (refused ones do not count) and no file: "Download missing" looks for it on the provider page */
    case never_downloaded = 'never_downloaded';

    /**
     * Whether the episode counts as missing: not when it is on its way, nor when it was removed on purpose.
     */
    public function isHole(): bool
    {
        return $this !== self::in_progress && $this !== self::removed;
    }

    /**
     * Whether this reason is shown rather than $other for an episode that has both.
     */
    public function winsOver(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }
}
