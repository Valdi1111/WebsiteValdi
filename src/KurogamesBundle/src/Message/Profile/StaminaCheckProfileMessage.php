<?php

namespace App\KurogamesBundle\Message\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Checks the Waveplates of one game profile against its threshold.
 */
#[AsMessage('kurogames')]
class StaminaCheckProfileMessage implements ProfileTaskMessageInterface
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
