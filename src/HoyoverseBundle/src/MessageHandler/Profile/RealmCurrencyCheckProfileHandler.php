<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Service\ReminderGate;
use App\HoyoverseBundle\Message\Profile\RealmCurrencyCheckProfileMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasRealmCurrencyInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Presenter\RealmCurrencyPresenter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @implements AbstractProfileTaskMessageHandler<RealmCurrencyCheckProfileMessage>
 */
#[AsMessageHandler]
class RealmCurrencyCheckProfileHandler extends AbstractProfileTaskMessageHandler
{
    private RealmCurrencyPresenter $realmCurrencyPresenter;

    private ReminderGate $reminderGate;

    #[Required]
    public function setRealmCurrencyPresenter(RealmCurrencyPresenter $realmCurrencyPresenter): void
    {
        $this->realmCurrencyPresenter = $realmCurrencyPresenter;
    }

    #[Required]
    public function setReminderGate(ReminderGate $reminderGate): void
    {
        $this->reminderGate = $reminderGate;
    }

    public function __invoke(RealmCurrencyCheckProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void
    {
        if (!$gameService instanceof HasRealmCurrencyInterface) {
            return;
        }

        $realm = $gameService->getRealmData($accountData);
        $current = $realm->getCurrentCoin();
        if (!$this->reminderGate->shouldNotify($accountData->getGameProfile(), ReminderGate::REALM_CURRENCY, $realm->isWithinThreshold($accountData), $current)) {
            return;
        }

        $notification = $this->realmCurrencyPresenter->present(
            $accountData->getGameProfile(),
            $realm,
            "Realm Currency Reminder",
            $realm->isFull() ? "Your realm currency is full!" : "Your realm currency is within the set threshold!"
        );

        $this->sendNotificationToAccountData($accountData, $notification);
        if ($this->notificationService->isReachable($accountData->getUser())) {
            $this->reminderGate->markNotified($accountData->getGameProfile(), ReminderGate::REALM_CURRENCY, $current);
        }
    }
}
