<?php

namespace App\AnimeBundle\Model\SeasonGaps;

use App\AnimeBundle\Model\EpisodeDownloadState;

/**
 * Consecutive episodes of a season folder that are not available for the same reason: one download (or more numbers of
 * a multi-episode one), or a run of episodes never downloaded.
 */
readonly class MissingEpisodes
{
    /**
     * @param non-empty-list<int> $numbers numbers of the season folder (after the offset), ascending
     * @param ?int $animeId the anime they belong to, an id of the tracker of the season folder: the trigger tracker of
     *                      the download, else the one the offsets give; null when no anime of the folder starts that low
     * @param ?int $downloadId the download that has them, null when never downloaded
     * @param ?EpisodeDownloadState $state the state of that download
     */
    public function __construct(
        public array                 $numbers,
        public MissingReason         $reason,
        public ?int                  $animeId,
        public ?int                  $downloadId = null,
        public ?EpisodeDownloadState $state = null,
    ) {
    }

    /**
     * @return array{episodes: string, count: int, reason: string, hole: bool, anime_id: ?int, download_id: ?int, state: ?string}
     */
    public function toArray(): array
    {
        return [
            'episodes' => SeasonGapsReport::ranges($this->numbers),
            'count' => count($this->numbers),
            'reason' => $this->reason->value,
            'hole' => $this->reason->isHole(),
            'anime_id' => $this->animeId,
            'download_id' => $this->downloadId,
            'state' => $this->state?->value,
        ];
    }
}
