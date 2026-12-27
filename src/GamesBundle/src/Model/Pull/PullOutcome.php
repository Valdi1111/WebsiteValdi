<?php

namespace App\GamesBundle\Model\Pull;

/**
 * Result of an S on a banner with a rate-up guarantee: after an S that is not the rate-up, the next one always is.
 */
enum PullOutcome: string
{
    /** The rate-up item, while no guarantee was active */
    case Win = 'win';
    /** Another item: the next S is guaranteed */
    case Loss = 'loss';
    /** The rate-up item right after a loss */
    case Guarantee = 'guarantee';

    /**
     * @param bool|null $isUp         Rate-up flag of the S, null when unknown
     * @param bool|null $previousIsUp Rate-up flag of the S before it, null when unknown or when the history starts here
     *
     * @return self|null null when the history does not tell
     */
    public static function of(?bool $isUp, ?bool $previousIsUp): ?self
    {
        return match (true) {
            $isUp === null => null,
            !$isUp => self::Loss,
            $previousIsUp === null => null,
            $previousIsUp => self::Win,
            default => self::Guarantee,
        };
    }
}
