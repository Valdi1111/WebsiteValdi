<?php

namespace App\KurogamesBundle\Message\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Notifies the new redeem codes to every eligible game profile ("code_redeem" task): Wuthering Waves codes are redeemed in game.
 */
#[AsMessage('kurogames')]
class CodeRedeemBatchMessage implements TaskMessageInterface, FeatureFlagMessageInterface
{
    public function getFeatureFlagField(): string
    {
        return 'codeRedeem';
    }
}
