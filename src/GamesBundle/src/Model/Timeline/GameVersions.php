<?php

namespace App\GamesBundle\Model\Timeline;

use App\GamesBundle\Entity\TimelineDate;

/**
 * When the versions of a game start and end, for the notices that name a version instead of a date ("After the Version
 * 7.3 update"). A limit that is not known is null.
 */
final readonly class GameVersions
{
    /**
     * @param array<string, array{start: ?TimelineDate, end: ?TimelineDate}> $versions by version ("7.3")
     */
    public function __construct(
        private array $versions = [],
    ) {
    }

    public function startOf(string $version): ?TimelineDate
    {
        return $this->versions[$version]['start'] ?? null;
    }

    public function endOf(string $version): ?TimelineDate
    {
        return $this->versions[$version]['end'] ?? null;
    }

    /**
     * End of the version that comes before another one ("before the v9.3 update").
     */
    public function endBefore(string $version): ?TimelineDate
    {
        $previous = array_filter(array_map(strval(...), array_keys($this->versions)), static fn (string $known): bool => version_compare($known, $version, '<'));
        usort($previous, version_compare(...));

        return $previous !== [] ? $this->endOf(end($previous)) : null;
    }
}
