<?php

namespace App\GamesBundle\Message;

use App\GamesBundle\Model\CheckIn\CheckInSlot;

/**
 * Check-in of a game profile. The ones of a scheduled run fill a slot of the summary of their user (CheckInSummaries).
 */
interface CheckInMessageInterface extends ProfileTaskMessageInterface
{
    public function getSlot(): ?CheckInSlot;
}
