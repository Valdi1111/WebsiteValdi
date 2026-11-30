<?php

namespace App\KurogamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Scheduled rebuild of the Wuthering Waves catalog from nanoka and irminsul.gg ("catalog_update" task).
 */
#[AsMessage('kurogames')]
class WwCatalogUpdateMessage implements TaskMessageInterface
{
}
