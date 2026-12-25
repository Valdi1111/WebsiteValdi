<?php

namespace App\AnimeBundle\Model\SeasonGaps;

/**
 * The episodes missing from a season folder, between the first and the last known one (see SeasonGaps).
 */
readonly class SeasonGapsReport
{
    /** A film: its folder has no episode numbers to follow */
    public const string SKIPPED_FILM = 'film';
    /** The temp folder: a mix of anime, with the provider numbers */
    public const string SKIPPED_TEMP = 'temp';

    /**
     * @param ?string $skipped why the folder is not looked at (SKIPPED_*), null when it is
     * @param bool $diskRead whether the files were read; false: from the download records only
     * @param ?int $first the lowest known episode, null when no episode of the folder has a number
     * @param ?int $last the highest known episode
     * @param list<MissingEpisodes> $rows the episodes in between that are not available, by number
     * @param int $start the episode the folder is expected to start with: the one after the lowest offset
     * @param ?int $total the highest episode the lists expect in the folder (offset + episodes of the anime), null when
     *                    unknown
     */
    public function __construct(
        public ?string $skipped = null,
        public bool    $diskRead = false,
        public ?int    $first = null,
        public ?int    $last = null,
        public array   $rows = [],
        public int     $start = 1,
        public ?int    $total = null,
    ) {
    }

    /**
     * The numbers of the holes: the episodes not available that are neither on their way nor removed on purpose.
     *
     * @param ?int $animeId only the ones of this anime
     * @param ?MissingReason $reason only the ones with this reason
     * @return list<int>
     */
    public function holes(?int $animeId = null, ?MissingReason $reason = null): array
    {
        $numbers = [];
        foreach ($this->rows as $row) {
            if ($row->reason->isHole() && ($animeId === null || $row->animeId === $animeId) && ($reason === null || $row->reason === $reason)) {
                array_push($numbers, ...$row->numbers);
            }
        }

        return $numbers;
    }

    /**
     * What the season folders table shows in the row of an anime: how many episodes its folder misses, which ones, and
     * how many of them belong to the anime. Null for a folder that is not looked at.
     *
     * @return array{count: int, episodes: string, own: int}|null
     */
    public function summaryFor(int $animeId): ?array
    {
        if ($this->skipped !== null) {
            return null;
        }
        $holes = $this->holes();

        return ['count' => count($holes), 'episodes' => self::ranges($holes), 'own' => count($this->holes($animeId))];
    }

    /**
     * Episode numbers in compact form: [8, 11, 12, 13] -> "8, 11-13".
     *
     * @param list<int> $numbers ascending
     */
    public static function ranges(array $numbers): string
    {
        $ranges = [];
        foreach ($numbers as $number) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1] === $number - 1) {
                $ranges[$last][1] = $number;
            } else {
                $ranges[] = [$number, $number];
            }
        }

        return implode(', ', array_map(static fn(array $range): string => $range[0] === $range[1] ? (string) $range[0] : $range[0] . '-' . $range[1], $ranges));
    }

    /**
     * @return array{skipped: ?string, disk_read: bool, first: ?int, last: ?int, count: int, episodes: string, rows: list<array>, starts_at: ?int, after: ?array{count: int, episodes: string, total: int}}
     */
    public function toArray(): array
    {
        $holes = $this->holes();

        return [
            'skipped' => $this->skipped,
            'disk_read' => $this->diskRead,
            'first' => $this->first,
            'last' => $this->last,
            'count' => count($holes),
            'episodes' => self::ranges($holes),
            'rows' => array_map(static fn(MissingEpisodes $row): array => $row->toArray(), $this->rows),
            // Only information: what comes before the first known episode was never wanted here (watched elsewhere), and
            // what comes after the last one may not have aired yet
            'starts_at' => $this->first !== null && $this->first > $this->start ? $this->first : null,
            'after' => $this->last !== null && $this->total !== null && $this->total > $this->last ? [
                'count' => $this->total - $this->last,
                'episodes' => $this->total === $this->last + 1 ? (string) $this->total : ($this->last + 1) . '-' . $this->total,
                'total' => $this->total,
            ] : null,
        ];
    }
}
