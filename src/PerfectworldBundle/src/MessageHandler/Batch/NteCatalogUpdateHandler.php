<?php

namespace App\PerfectworldBundle\MessageHandler\Batch;

use App\PerfectworldBundle\Exception\NteAssetsNotGlobalException;
use App\PerfectworldBundle\Message\Batch\NteCatalogUpdateMessage;
use App\PerfectworldBundle\Service\Catalog\NteCatalogUpdater;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An aborted build throws: the transport retries it, then the previous catalog stays in use.
 *
 * A datamine of another region (NteAssetsNotGlobalException) ends the run instead: the repository alternates
 * between CN and Global datamines, a retry would read the same README, and the next scheduled run tries again.
 * The updater has already logged it as a warning, so there is no retry and no failed message.
 */
#[AsMessageHandler]
class NteCatalogUpdateHandler
{
    public function __construct(
        private readonly NteCatalogUpdater $updater,
    ) {
    }

    public function __invoke(NteCatalogUpdateMessage $message): void
    {
        try {
            $this->updater->update();
        } catch (\RuntimeException $e) {
            // Not a Global datamine: already logged as a warning, the next scheduled run tries again
            if ($e->getPrevious() instanceof NteAssetsNotGlobalException) {
                return;
            }

            throw $e;
        }
    }
}
