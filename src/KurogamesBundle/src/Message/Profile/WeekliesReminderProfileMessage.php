<?php

namespace App\KurogamesBundle\Message\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Reminds one game profile of the weekly challenges it has left.
 */
#[AsMessage('kurogames')]
class WeekliesReminderProfileMessage implements ProfileTaskMessageInterface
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
