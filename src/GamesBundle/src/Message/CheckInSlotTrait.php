<?php

namespace App\GamesBundle\Message;

use App\GamesBundle\Model\CheckIn\CheckInSlot;

/**
 * @mixin CheckInMessageInterface
 */
trait CheckInSlotTrait
{
    /** Plain property with a default: messages queued before it existed unserialize with none */
    private ?CheckInSlot $slot = null;

    public function getSlot(): ?CheckInSlot
    {
        return $this->slot;
    }

    public function withSlot(?CheckInSlot $slot): static
    {
        $message = clone $this;
        $message->slot = $slot;

        return $message;
    }
}
