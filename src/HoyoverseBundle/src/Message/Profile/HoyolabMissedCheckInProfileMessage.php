<?php

namespace App\HoyoverseBundle\Message\Profile;

use App\GamesBundle\Message\CheckInMessageInterface;
use App\GamesBundle\Message\CheckInSlotTrait;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Second check-in pass for a profile: claims a reward still unclaimed before the daily reset.
 */
#[AsMessage('hoyoverse')]
class HoyolabMissedCheckInProfileMessage implements CheckInMessageInterface
{
    use CheckInSlotTrait;

    public function __construct(
        private readonly int $gameProfileId
    )
    {
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }
}