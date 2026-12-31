<?php

namespace App\GamesBundle\MessageHandler;

use App\GamesBundle\Model\CheckIn\CheckInSlot;
use App\GamesBundle\Service\CheckIn\CheckInSummaries;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * For the batch handlers of the check-ins: each profile gets its slot in the summary of its user.
 */
trait CheckInBatchTrait
{
    private CheckInSummaries $checkInSummaries;

    #[Required]
    public function setCheckInSummaries(CheckInSummaries $checkInSummaries): void
    {
        $this->checkInSummaries = $checkInSummaries;
    }

    private function openSlot(string $task, int $gameProfileId): ?CheckInSlot
    {
        $profile = $this->gameProfileRepository->find($gameProfileId);

        return $profile !== null ? $this->checkInSummaries->open($task, $profile) : null;
    }
}
