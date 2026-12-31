<?php

namespace App\GryphlineBundle\Message\Profile;

use App\GamesBundle\Message\CheckInMessageInterface;
use App\GamesBundle\Message\CheckInSlotTrait;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Run daily Skport check-in for a profile
 */
#[AsMessage('gryphline')]
class SkportCheckInProfileMessage implements CheckInMessageInterface
{
    use CheckInSlotTrait;

    public function __construct(
        private readonly int $gameProfileId
    ) {
    }

    public function getGameProfileId(): int
    {
        return $this->gameProfileId;
    }
}
