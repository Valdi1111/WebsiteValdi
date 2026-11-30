<?php

namespace App\KurogamesBundle\Message\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Notifies one game profile of the redeem codes it was not told about yet.
 */
#[AsMessage('kurogames')]
class CodeRedeemProfileMessage implements ProfileTaskMessageInterface
{
    public function __construct(
        private readonly int $gameProfileId,
    ) {
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }
}
