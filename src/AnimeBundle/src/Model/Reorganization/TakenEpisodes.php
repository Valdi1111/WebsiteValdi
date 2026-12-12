<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * Episode numbers already used in a season folder by something else than the anime being placed there: a download
 * record of another anime, or a video file that no record uses (see FolderEpisodeNumbers).
 */
readonly class TakenEpisodes
{
    /**
     * @param list<int|float> $numbers the episode numbers (a range lists its numbers)
     * @param ?int $downloadId the record, null for a file without record
     * @param ?string $tracker trigger tracker of the record (null: a file, or a record without trigger)
     * @param string $file the file name (of the record, or found on disk)
     * @param bool $removed a record marked as removed: its file is gone on purpose, its numbers are still used
     */
    public function __construct(
        public array   $numbers,
        public ?int    $downloadId,
        public ?string $tracker,
        public ?int    $trackerId,
        public string  $file,
        public bool    $removed = false,
    ) {
    }

    public function isRecord(): bool
    {
        return $this->downloadId !== null;
    }

    /**
     * Who uses the numbers, in a few words: "download #45 of myanimelist #1234", "the file X.mp4 (no record)"
     */
    public function describe(): string
    {
        if ($this->downloadId === null) {
            return sprintf('the file %s (no record)', $this->file);
        }
        $owner = $this->tracker !== null ? sprintf(' of %s #%d', $this->tracker, $this->trackerId) : '';

        return sprintf('download #%d%s%s', $this->downloadId, $owner, $this->removed ? ' (removed)' : '');
    }

    /**
     * The highest number, or null when there is none
     */
    public function max(): int|float|null
    {
        return $this->numbers === [] ? null : max($this->numbers);
    }
}
