<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Library;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Queues the scan of a library: the same command that runs at night, on the operations_async worker.
 *
 * @phpstan-import-type Scan from ScanProgress
 */
class ScanStarter
{
    public function __construct(
        private readonly ScanProgress        $progress,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /**
     * @return Scan its state, or the one of the scan of the library already waiting or running
     */
    public function start(Library $library): array
    {
        $progress = $this->progress->of($library);
        if ($progress->isActive()) {
            return $progress->get();
        }
        $scan = $progress->queue();
        // Not tried again by the queue: a failed scan is in the panel, and the button starts a new one
        $this->bus->dispatch(new RunCommandMessage("manga:scan --library={$library->getId()}", throwOnFailure: false), [new TransportNamesStamp('operations_async')]);

        return $scan;
    }
}
