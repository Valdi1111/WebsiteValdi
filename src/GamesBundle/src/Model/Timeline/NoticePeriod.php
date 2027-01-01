<?php

namespace App\GamesBundle\Model\Timeline;

use App\GamesBundle\Entity\TimelineDate;

/**
 * Start and end of an event, as its in-game notice writes them (NoticePeriodParser).
 */
final readonly class NoticePeriod
{
    public function __construct(
        public TimelineDate $start,
        public TimelineDate $end,
    ) {
    }

    /**
     * Key of an event that its source gives without an id, or under more than one. The day tells apart the runs of an
     * event that comes back.
     */
    public function keyOf(string $name): string
    {
        return sprintf('%s|%s', mb_strtolower(mb_substr($name, 0, 170)), $this->start->toInstant(new \DateTimeZone('UTC'))->format('Y-m-d'));
    }
}
