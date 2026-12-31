<?php

namespace App\GamesBundle\Service\Status;

use Psr\Clock\ClockInterface;

/**
 * The time left to the game API calls that a page waits for. The web server has few PHP processes, and one of them
 * waits for the whole read: with the timeouts of the scheduled tasks (10 seconds per call, several calls per profile), a
 * game API that does not answer would hold it for all of them, and a few visits would stop the whole site.
 *
 * Outside run() there is no limit: scheduled tasks, chat bot and commands keep the timeouts of the HTTP clients.
 */
class LiveReadDeadline
{
    private ?float $endsAt = null;

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * @template T
     * @param \Closure(): T $read
     * @return T
     */
    public function run(float $seconds, \Closure $read): mixed
    {
        $this->endsAt = $this->now() + $seconds;

        try {
            return $read();
        } finally {
            $this->endsAt = null;
        }
    }

    /**
     * The "max_duration" of a call started now, null without a limit. Never 0, which means no limit to the HTTP client:
     * a call made too late fails at once, and what is already cached is still read.
     */
    public function getSecondsLeft(): ?float
    {
        return $this->endsAt === null ? null : max(0.001, $this->endsAt - $this->now());
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
