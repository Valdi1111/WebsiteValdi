<?php

namespace App\AnimeBundle\Service\Tracker;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Queues the refresh of the list of a tracker: the same command that runs at night, on the operations_async worker.
 *
 * @phpstan-import-type Refresh from ListRefreshProgress
 */
class ListRefreshStarter
{
    public function __construct(
        private readonly ListRefreshProgress $progress,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * @param bool $userChanged the user name of the tracker was just saved: a refresh that runs may be reading the list of
     *                          the old one, and another one is queued behind it. One that waits reads the new name
     *
     * @return Refresh its state, or the one of the refresh of the list already waiting or running
     */
    public function start(string $tracker, bool $userChanged = false): array
    {
        $progress = $this->progress->of($tracker);
        $isActive = $progress->isActive();
        $refresh = $isActive ? $progress->get() : $progress->queue();
        if ($isActive && (!$userChanged || $refresh['status'] === 'queued')) {
            return $refresh;
        }
        // Not tried again by the queue: a failed refresh is in the panel, and "Sync" starts a new one
        $this->bus->dispatch(new RunCommandMessage("anime:cache-refresh --tracker $tracker", throwOnFailure: false), [new TransportNamesStamp('operations_async')]);

        return $refresh;
    }
}
