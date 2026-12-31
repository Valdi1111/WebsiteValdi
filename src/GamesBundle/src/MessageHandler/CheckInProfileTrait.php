<?php

namespace App\GamesBundle\MessageHandler;

use App\GamesBundle\Message\CheckInMessageInterface;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\CheckIn\CheckInOutcome;
use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * For the handlers of the check-in of a profile: the outcome goes in the summary of the user. A check-in run by hand for
 * one profile (--profile-id) has no slot, and its handler sends a notification.
 */
trait CheckInProfileTrait
{
    private CheckInSummaries $checkInSummaries;

    #[Required]
    public function setCheckInSummaries(CheckInSummaries $checkInSummaries): void
    {
        $this->checkInSummaries = $checkInSummaries;
    }

    private function handleCheckIn(CheckInMessageInterface $message): void
    {
        $this->handleProfile($message);

        // Only a slot still open: the task of a lost session ends quietly, without an outcome
        $this->closeSlot($message, CheckInOutcome::sessionLost());
    }

    /**
     * @return bool false when no summary waits for this check-in: its handler sends a notification
     */
    private function closeSlot(ProfileTaskMessageInterface $message, CheckInOutcome $outcome): bool
    {
        $slot = $message instanceof CheckInMessageInterface ? $message->getSlot() : null;

        return $slot !== null && $this->checkInSummaries->close($slot, $outcome);
    }
}
