<?php

namespace App\AnimeBundle\Model\Library;

use App\AnimeBundle\Model\EpisodeDownloadState;

/**
 * The values of one download the library check needs (read in one query, see EpisodeDownloadRepository).
 */
readonly class LibraryRecord
{
    public function __construct(
        public int                  $id,
        public EpisodeDownloadState $state,
        public string               $provider,
        public string               $episodeUrl,
        public ?string              $folder,
        public ?string              $file,
        public ?string              $episode,
        public ?string              $originalEpisode,
        public ?string              $originalFile,
        /** One of its attempts completed: the file was downloaded at least once */
        public bool                 $hasCompletedAttempt,
        /** Trigger tracker, null when the download has none */
        public ?string              $tracker = null,
        public ?int                 $trackerId = null,
        /** Marked as removed in the library check: its file is gone on purpose */
        public ?\DateTimeImmutable  $removedAt = null,
        /** The library its folder is relative to */
        public Library              $library = Library::series,
    ) {
    }

    /**
     * The series the download belongs to: its trigger tracker anime, or the provider anime page when it has none.
     */
    public function seriesKey(): string
    {
        return $this->tracker !== null
            ? $this->tracker . ':' . $this->trackerId
            : $this->provider . ':' . self::animePage($this->episodeUrl);
    }

    /**
     * Anime page of an episode page URL: the URL without its last segment.
     */
    public static function animePage(string $episodeUrl): string
    {
        return (string) preg_replace('#/[^/]*$#', '', rtrim($episodeUrl, '/'));
    }

    public function isRejected(): bool
    {
        return $this->state->isRejected();
    }
}
