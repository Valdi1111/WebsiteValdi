<?php

namespace App\ElementagamesBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Pull\PullsReminderNotifier;
use App\ElementagamesBundle\Message\Batch\PullsReminderBatchMessage;
use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every active profile with the reminder on: no game of this provider syncs its pulls by itself.
 */
#[AsMessageHandler]
class PullsReminderBatchHandler
{
    public function __construct(
        private readonly ElementagamesGameProfileRepository $gameProfileRepository,
        private readonly PullsReminderNotifier $notifier,
    ) {
    }

    public function __invoke(PullsReminderBatchMessage $message): void
    {
        $this->notifier->remind($this->gameProfileRepository->findBy(['active' => true, 'pullsReminder' => true]));
    }
}
