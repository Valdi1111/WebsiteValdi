<?php

namespace App\GryphlineBundle\Model;

/**
 * TimeRangeTable.json of AkeData: when the events and the banners of Endfield open and close, by time id. Each id has
 * one range per server, in the local time of the server.
 */
final readonly class TimeRangeTable
{
    /**
     * Position of each server in the ranges, by time zone key of the profiles (GryphlineGameProfile). The first range is
     * for the Chinese server.
     */
    private const array POSITIONS = ['SEA' => 1, 'US_EU' => 2];

    /** Hours from UTC of each server */
    public const array OFFSETS = ['SEA' => 8, 'US_EU' => -5];

    /**
     * @param array<int|string, mixed> $rows
     */
    public function __construct(
        private array $rows,
    ) {
    }

    /**
     * The opening and the closing of a time id on a server, as the times of IrminsulPhaseNormalizer; a side is null when
     * the table has none, as the closing of what is permanent.
     *
     * @return array{open: array{at: string, offset: int}|null, close: array{at: string, offset: int}|null}
     */
    public function find(string $timeId, string $region): array
    {
        $range = $this->rows[$timeId]['timeRangeList'][self::POSITIONS[$region]] ?? null;

        return ['open' => self::parse($range['openTime'] ?? null, $region), 'close' => self::parse($range['closeTime'] ?? null, $region)];
    }

    /**
     * Ids of the stages of a time id: "<id>_2", "<id>_stage_2".
     *
     * @return list<string>
     */
    public function stagesOf(string $timeId): array
    {
        return array_map(strval(...), array_values(preg_grep(sprintf('/^%s_(?:stage_)?\d+$/', preg_quote($timeId, '/')), array_keys($this->rows)) ?: []));
    }

    /**
     * @return array{at: string, offset: int}|null
     */
    private static function parse(mixed $time, string $region): ?array
    {
        $date = is_string($time) ? \DateTimeImmutable::createFromFormat('!Y/n/j G:i:s', $time, new \DateTimeZone('UTC')) : false;

        return $date !== false ? ['at' => $date->format('Y-m-d H:i:s'), 'offset' => self::OFFSETS[$region]] : null;
    }
}
