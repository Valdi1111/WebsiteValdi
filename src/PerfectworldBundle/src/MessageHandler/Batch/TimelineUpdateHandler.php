<?php

namespace App\PerfectworldBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Timeline\TimelineUpdater;
use App\PerfectworldBundle\Message\Batch\TimelineUpdateMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A source that cannot be read throws: the transport retries the whole task, which changes nothing for the others.
 */
#[AsMessageHandler]
class TimelineUpdateHandler
{
    public function __construct(
        private readonly TimelineUpdater $updater,
    ) {
    }

    public function __invoke(TimelineUpdateMessage $message): void
    {
        $this->updater->update('perfectworld');
    }
}
