<?php

namespace App\Tests\GamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;

final class FakeTimelineReader implements TimelineReaderInterface
{
    /**
     * @param list<TimelineItem>|\Throwable $answer
     * @param list<TimelineKind>            $kinds
     */
    public function __construct(
        public array|\Throwable $answer,
        private readonly string $game = 'hsr',
        private readonly string $provider = 'hoyoverse',
        private readonly array $kinds = [TimelineKind::Event],
    ) {
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getGame(): string
    {
        return $this->game;
    }

    public function getKinds(): array
    {
        return $this->kinds;
    }

    public function read(): array
    {
        return is_array($this->answer) ? $this->answer : throw $this->answer;
    }
}
