<?php

namespace App\GamesBundle\Model\Status;

/**
 * One section in the compact view of a profile. $attention marks something the player can act on now (stamina at the
 * threshold, dailies not done, expeditions back...), as the matching reminder would.
 *
 * $until is the instant a countdown of the value ends at (the stamina is full), for a view that shows the time too.
 *
 * $items are the parts of a value that lists several things, for a view that gives each its own line.
 *
 * $endsAt is the instant after which what is left to do is lost (weekly reset, end of an endgame period), for a view
 * that makes the last days stand out. $urgentFrom is when they begin, for what has a window in the configuration (the
 * endgames).
 */
final readonly class SummaryLine
{
    /**
     * @param list<string> $items
     */
    public function __construct(
        public string $label,
        public string $value,
        public string $icon,
        public bool $attention = false,
        public ?\DateTimeImmutable $until = null,
        public array $items = [],
        public ?\DateTimeImmutable $endsAt = null,
        public ?\DateTimeImmutable $urgentFrom = null,
    ) {
    }
}
