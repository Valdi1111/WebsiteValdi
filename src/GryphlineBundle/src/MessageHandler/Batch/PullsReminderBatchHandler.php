<?php

namespace App\GryphlineBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Pull\PullsReminderNotifier;
use App\GryphlineBundle\Message\Batch\PullsReminderBatchMessage;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Profiles with the automatic sync turned off.
 */
#[AsMessageHandler]
class PullsReminderBatchHandler
{
    public function __construct(
        private readonly GryphlineGameProfileRepository $gameProfileRepository,
        private readonly PullsReminderNotifier $notifier,
    ) {
    }

    public function __invoke(PullsReminderBatchMessage $message): void
    {
        $this->notifier->remind($this->gameProfileRepository->findBy(['active' => true, 'pullsReminder' => true, 'syncPulls' => false]));
    }
}
