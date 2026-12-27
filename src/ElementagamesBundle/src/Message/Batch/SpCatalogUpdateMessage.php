<?php

namespace App\ElementagamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Scheduled rebuild of the Silver Palace catalog from sp.everness.info ("catalog_update" task).
 */
#[AsMessage('elementagames')]
class SpCatalogUpdateMessage implements TaskMessageInterface
{
}
