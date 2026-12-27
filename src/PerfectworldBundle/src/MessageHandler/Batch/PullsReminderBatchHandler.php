<?php

namespace App\PerfectworldBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Pull\PullsReminderNotifier;
use App\PerfectworldBundle\Message\Batch\PullsReminderBatchMessage;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every active profile with the reminder on: no game of this provider syncs its pulls by itself.
 */
#[AsMessageHandler]
class PullsReminderBatchHandler
{
    public function __construct(
        private readonly PerfectworldGameProfileRepository $gameProfileRepository,
        private readonly PullsReminderNotifier $notifier,
    ) {
    }

    public function __invoke(PullsReminderBatchMessage $message): void
    {
        $this->notifier->remind($this->gameProfileRepository->findBy(['active' => true, 'pullsReminder' => true]));
    }
}
