<?php

namespace App\KurogamesBundle\Model\Catalog;

/**
 * One phase of a featured banner type, with its rate-up items. Phases of a type can overlap.
 */
final readonly class WwBannerPhase
{
    /**
     * @param string             $version  Phase label of the source (e.g. "2.6.1")
     * @param \DateTimeImmutable $startAt  Start of the phase, UTC
     * @param \DateTimeImmutable $endAt    End of the phase, UTC
     * @param list<int>          $featured Game ids of the rate-up items
     * @param string|null        $title      Name of the source for the special entries (e.g. "Starpath Reverbs")
     * @param bool               $incomplete Whether $featured misses a rate-up item (a name of the source matched no item)
     */
    public function __construct(
        public string $version,
        public \DateTimeImmutable $startAt,
        public \DateTimeImmutable $endAt,
        public array $featured = [],
        public ?string $title = null,
        public bool $incomplete = false,
    ) {
    }
}
