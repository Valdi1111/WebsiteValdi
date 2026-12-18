<?php

namespace App\KurogamesBundle\Message\Batch;

use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Renews the accounts whose access token is about to expire ("token_refresh" task), so the rotating auto token stays alive.
 */
#[AsMessage('kurogames')]
class TokenRefreshBatchMessage implements TaskMessageInterface
{
}
