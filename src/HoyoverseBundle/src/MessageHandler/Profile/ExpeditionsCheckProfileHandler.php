<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\HoyoverseBundle\Message\Profile\ExpeditionsCheckProfileMessage;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Service\ReminderGate;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasExpeditionsInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Presenter\ExpeditionsPresenter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @implements AbstractProfileTaskMessageHandler<ExpeditionsCHeckProfileMessage>
 */
#[AsMessageHandler]
class ExpeditionsCheckProfileHandler extends AbstractProfileTaskMessageHandler
{
    private ExpeditionsPresenter $expeditionsPresenter;

    private ReminderGate $reminderGate;

    #[Required]
    public function setExpeditionsPresenter(ExpeditionsPresenter $expeditionsPresenter): void
    {
        $this->expeditionsPresenter = $expeditionsPresenter;
    }

    #[Required]
    public function setReminderGate(ReminderGate $reminderGate): void
    {
        $this->reminderGate = $reminderGate;
    }

    public function __invoke(ExpeditionsCHeckProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void
    {
        if (!$gameService instanceof HasExpeditionsInterface) {
            return;
        }

        $expeditions = $gameService->getExpeditionsData($accountData);
        // No expedition in the notes: none was sent out, or HoYoLAB does not report them
        $amount = $expeditions->isEmpty() ? null : 1;
        if (!$this->reminderGate->shouldNotify($accountData->getGameProfile(), ReminderGate::EXPEDITION, $expeditions->allDone(), $amount)) {
            return;
        }

        $notification = $this->expeditionsPresenter->present(
            $accountData->getGameProfile(),
            $expeditions,
            "Expeditions Reminder",
            "All expeditions are completed!"
        );

        $this->sendNotificationToAccountData($accountData, $notification);
        if ($this->notificationService->isReachable($accountData->getUser())) {
            $this->reminderGate->markNotified($accountData->getGameProfile(), ReminderGate::EXPEDITION, $amount);
        }
    }
}
