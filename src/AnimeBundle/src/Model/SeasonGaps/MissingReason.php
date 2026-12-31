<?php

namespace App\AnimeBundle\Model\SeasonGaps;

/**
 * Why an episode is not available (see SeasonGaps).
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
    /** An admin stopped its first download: "Retry" */
    case cancelled = 'cancelled';
    /** Downloaded, but its file is not in the folder (or only pieces of it are): "Redownload". Needs the disk */
    case file_missing = 'file_missing';
    /** Marked as removed in the library check: gone on purpose. Not a hole, never proposed */
    case removed = 'removed';
    /** No download (refused ones do not count) and no file: "Download missing" looks for it on the provider page */
    case never_downloaded = 'never_downloaded';
    /**
     * Never downloaded either, but after the last episode known to be out, of an anime that has not finished airing (or
     * nobody knows): perhaps not out yet. Not a hole, but "Download missing" looks for it too
     */
    case not_out = 'not_out';

    /**
     * Whether the episode counts as missing: not when it is on its way, removed on purpose or perhaps not out yet.
     */
    public function isHole(): bool
    {
        return !in_array($this, [self::in_progress, self::removed, self::not_out], true);
    }

    /**
     * Whether this reason is shown rather than $other for an episode that has both.
     */
    public function winsOver(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }
}
