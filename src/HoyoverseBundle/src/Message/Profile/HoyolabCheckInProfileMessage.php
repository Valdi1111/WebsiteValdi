<?php

namespace App\HoyoverseBundle\Message\Profile;

use App\GamesBundle\Message\CheckInMessageInterface;
use App\GamesBundle\Message\CheckInSlotTrait;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Claims the daily HoYoLAB check-in reward of a game profile ("hoyolab_check_in" task).
 */
#[AsMessage('hoyoverse')]
class HoyolabCheckInProfileMessage implements CheckInMessageInterface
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