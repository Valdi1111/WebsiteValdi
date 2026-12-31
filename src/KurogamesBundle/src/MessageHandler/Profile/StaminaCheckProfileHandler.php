<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Presenter\StaminaPresenter;
use App\GamesBundle\Service\ReminderGate;
use App\KurogamesBundle\Message\Profile\StaminaCheckProfileMessage;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends AbstractProfileTaskMessageHandler<StaminaCheckProfileMessage>
 */
#[AsMessageHandler]
class StaminaCheckProfileHandler extends AbstractProfileTaskMessageHandler
{
    private StaminaPresenter $staminaPresenter;

    private ReminderGate $reminderGate;

    #[Required]
    public function setStaminaPresenter(StaminaPresenter $staminaPresenter): void
    {
        $this->staminaPresenter = $staminaPresenter;
    }

    #[Required]
    public function setReminderGate(ReminderGate $reminderGate): void
    {
        $this->reminderGate = $reminderGate;
    }

    public function __invoke(StaminaCheckProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message,
    ): void {
        if (!$gameService instanceof HasStaminaInterface) {
            return;
        }

        // Waveplates regenerate on the server: their count is current even when the rest of the save is not
        $stamina = $gameService->getStaminaData($accountData);
        $current = $stamina->getCurrentStamina();
        if (!$this->reminderGate->shouldNotify($accountData->getGameProfile(), ReminderGate::STAMINA, $stamina->isWithinThreshold($accountData), $current)) {
            return;
        }

        $notification = $this->staminaPresenter->present(
            $accountData->getGameProfile(),
            $stamina,
            'Stamina Reminder',
            $stamina->isFull() ? 'Your Waveplates are full!' : 'Your Waveplates are within the set threshold!'
        );

        $this->sendNotificationToAccountData($accountData, $notification);
        if ($this->notificationService->isReachable($accountData->getUser())) {
            $this->reminderGate->markNotified($accountData->getGameProfile(), ReminderGate::STAMINA, $current);
        }
    }
}
