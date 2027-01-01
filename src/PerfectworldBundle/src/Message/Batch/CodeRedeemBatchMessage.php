<?php

namespace App\PerfectworldBundle\Message\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\TaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Notifies the new redeem codes to every eligible game profile ("code_redeem" task): they are redeemed in game.
 */
#[AsMessage('perfectworld')]
class CodeRedeemBatchMessage implements TaskMessageInterface, FeatureFlagMessageInterface
{
    public function getFeatureFlagField(): string
    {
        return 'codeRedeem';
    }
}
