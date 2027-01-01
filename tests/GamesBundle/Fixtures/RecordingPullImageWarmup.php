<?php

namespace App\Tests\GamesBundle\Fixtures;

use App\GamesBundle\Service\PullImageWarmup;

/**
 * Keeps the games whose images were asked for, and makes none.
 */
class RecordingPullImageWarmup extends PullImageWarmup
{
    /** @var list<string> */
    public array $started = [];

    public function __construct()
    {
    }

    public function start(string $gameBiz): void
    {
        $this->started[] = $gameBiz;
    }
}
