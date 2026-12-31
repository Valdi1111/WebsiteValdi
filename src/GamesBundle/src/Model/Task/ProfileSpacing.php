<?php

namespace App\GamesBundle\Model\Task;

use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Pace of the messages of a batch: the profiles of the same game start SECONDS apart, so that a game API does not get
 * the same call for several players in a row. The profiles of different games start together.
 *
 * The messages wait in the queue, not in the worker, which handles those of the other providers meanwhile.
 */
final class ProfileSpacing
{
    /** No limit of the games is known: close to the 6 seconds between two code redemptions */
    public const int SECONDS = 5;

    /** @var array<string, int> */
    private array $profilesPerGame = [];

    /**
     * @return list<DelayStamp> the stamps for every message of the next profile of the game
     */
    public function next(string $game): array
    {
        $position = $this->profilesPerGame[$game] ?? 0;
        $this->profilesPerGame[$game] = $position + 1;

        return $position > 0 ? [new DelayStamp($position * self::SECONDS * 1000)] : [];
    }
}
