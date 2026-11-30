<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\KurogamesBundle\Message\Batch\WwCatalogUpdateMessage;
use App\KurogamesBundle\Service\Catalog\WwCatalogUpdater;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An aborted build throws: the transport retries it, then the previous catalog stays in use.
 */
#[AsMessageHandler]
class WwCatalogUpdateHandler
{
    public function __construct(
        private readonly WwCatalogUpdater $updater,
    ) {
    }

    public function __invoke(WwCatalogUpdateMessage $message): void
    {
        $this->updater->update();
    }
}
