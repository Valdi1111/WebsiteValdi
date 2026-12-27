<?php

namespace App\ElementagamesBundle\MessageHandler\Batch;

use App\ElementagamesBundle\Message\Batch\SpCatalogUpdateMessage;
use App\ElementagamesBundle\Service\Catalog\SpCatalogUpdater;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An aborted build throws: the transport retries it, then the previous catalog stays in use.
 */
#[AsMessageHandler]
class SpCatalogUpdateHandler
{
    public function __construct(
        private readonly SpCatalogUpdater $updater,
    ) {
    }

    public function __invoke(SpCatalogUpdateMessage $message): void
    {
        $this->updater->update();
    }
}
