<?php

namespace App\GamesBundle\Model\CheckIn;

/**
 * Line of a summary that the check-in of a game profile fills when it ends. It travels in the message of the check-in; a
 * check-in run by hand for one profile (--profile-id) has none and sends a notification of its own.
 */
final readonly class CheckInSlot
{
    /**
     * @param string $task    "check_in" or "missed_check_in", which have a summary each
     * @param string $profile reference of the profile (GameProfileRef)
     */
    public function __construct(
        public string $task,
        public int $userId,
        public string $profile,
    ) {
    }
}
