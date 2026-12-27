<?php

namespace App\AnimeBundle\Model\SeasonGaps;

/**
 * The episodes missing from a season folder, or of an anime without one (see SeasonGaps).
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
     * @param list<MissingEpisodes> $rows the episodes that are not available, by number
     */
    public function __construct(
        public ?string $skipped = null,
        public bool    $diskRead = false,
        public ?int    $first = null,
        public ?int    $last = null,
        public array   $rows = [],
    ) {
    }

    /**
     * The numbers of the holes: the episodes that count as missing (MissingReason::isHole()).
     *
     * @param ?int $animeId only the ones of this anime
     * @return list<int>
     */
    public function holes(?int $animeId = null): array
    {
        return self::numbers(array_filter($this->rows, static fn(MissingEpisodes $row): bool => $row->reason->isHole() && ($animeId === null || $row->animeId === $animeId)));
    }

    /**
     * The numbers not available for this reason, holes or not.
     *
     * @return list<int>
     */
    public function numbersWith(MissingReason $reason): array
    {
        return self::numbers(array_filter($this->rows, static fn(MissingEpisodes $row): bool => $row->reason === $reason));
    }

    /**
     * The same report with the episodes of one anime only, when several share the folder.
     */
    public function of(int $animeId): self
    {
        return new self($this->skipped, $this->diskRead, $this->first, $this->last, array_values(array_filter($this->rows, static fn(MissingEpisodes $row): bool => $row->animeId === $animeId)));
    }

    /**
     * What a table shows in the row of an anime: how many episodes its folder misses, which ones, and
     * how many of them belong to the anime, and whether the files were looked at. Null for a folder that is not looked at.
     *
     * @return array{count: int, episodes: string, own: int, disk_read: bool}|null
     */
    public function summaryFor(int $animeId): ?array
    {
        if ($this->skipped !== null) {
            return null;
        }
        $holes = $this->holes();

        return ['count' => count($holes), 'episodes' => self::ranges($holes), 'own' => count($this->holes($animeId)), 'disk_read' => $this->diskRead];
    }

    /**
     * @param array<MissingEpisodes> $rows
     * @return list<int>
     */
    private static function numbers(array $rows): array
    {
        return array_merge(...array_values(array_map(static fn(MissingEpisodes $row): array => $row->numbers, $rows)));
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
     * @return array{skipped: ?string, disk_read: bool, first: ?int, last: ?int, count: int, episodes: string, rows: list<array>}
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
        ];
    }
}
