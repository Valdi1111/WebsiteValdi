<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Pull\PullsReminderNotifier;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Batch\PullsReminderBatchMessage;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Profiles without the automatic sync: turned off, not available for the game (Honkai: Star Rail), or turned on for an
 * account without stoken_v2, which the sync skips.
 */
#[AsMessageHandler]
class PullsReminderBatchHandler
{
    public function __construct(
        private readonly HoyoverseGameProfileRepository $gameProfileRepository,
        private readonly PullsReminderNotifier $notifier,
        private readonly HoyolabCookieUtilsService $cookieUtils,
    ) {
    }

    public function __invoke(PullsReminderBatchMessage $message): void
    {
        $this->notifier->remind(array_filter(
            $this->gameProfileRepository->findBy(['active' => true, 'pullsReminder' => true]),
            fn (HoyoverseGameProfile $profile): bool => !$profile->isSyncPulls() || !$this->cookieUtils->canAutoRenew($profile->getAccount()?->getCookie()),
        ));
    }
}
