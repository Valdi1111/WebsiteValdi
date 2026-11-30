<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\GamesBundle\Presenter\WeekliesPresenter;
use App\KurogamesBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends AbstractProfileTaskMessageHandler<WeekliesReminderProfileMessage>
 */
#[AsMessageHandler]
class WeekliesReminderProfileHandler extends AbstractProfileTaskMessageHandler
{
    private WeekliesPresenter $weekliesPresenter;

    #[Required]
    public function setWeekliesPresenter(WeekliesPresenter $weekliesPresenter): void
    {
        $this->weekliesPresenter = $weekliesPresenter;
    }

    public function __invoke(WeekliesReminderProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message,
    ): void {
        if (!$gameService instanceof HasWeekliesInterface) {
            return;
        }

        $weeklies = $gameService->getWeekliesData($accountData);
        if ($weeklies->allDone()) {
            return;
        }

        $notification = $this->weekliesPresenter->present(
            $accountData->getGameProfile(),
            $weeklies,
            'Weeklies Reminder',
            "Don't Forget Your Weekly Challenges!\n".self::DATA_NOTE
        );

        $this->sendNotificationToAccountData($accountData, $notification);
    }
}
