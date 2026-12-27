<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Pull\PullsReminderNotifier;
use App\HoyoverseBundle\Message\Batch\PullsReminderBatchMessage;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Profiles without the automatic sync: turned off, or not available for the game (Honkai: Star Rail).
 */
#[AsMessageHandler]
class PullsReminderBatchHandler
{
    public function __construct(
        private readonly HoyoverseGameProfileRepository $gameProfileRepository,
        private readonly PullsReminderNotifier $notifier,
    ) {
    }

    public function __invoke(PullsReminderBatchMessage $message): void
    {
        $this->notifier->remind($this->gameProfileRepository->findBy(['active' => true, 'pullsReminder' => true, 'syncPulls' => false]));
    }
}
