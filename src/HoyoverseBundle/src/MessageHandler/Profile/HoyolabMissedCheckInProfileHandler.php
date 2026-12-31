<?php

namespace App\HoyoverseBundle\MessageHandler\Profile;

use App\GamesBundle\Model\CheckIn\CheckInOutcome;
use App\GamesBundle\MessageHandler\CheckInProfileTrait;
use App\HoyoverseBundle\Exception\SignInRiskException;
use App\HoyoverseBundle\Message\Profile\HoyolabMissedCheckInProfileMessage;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasHoyolabCheckInInterface;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @implements AbstractProfileTaskMessageHandler<HoyolabMissedCheckInProfileMessage>
 */
#[AsMessageHandler]
class HoyolabMissedCheckInProfileHandler extends AbstractProfileTaskMessageHandler
{
    use CheckInProfileTrait;
    use HoyolabCheckInNotificationTrait;

    public function __invoke(HoyolabMissedCheckInProfileMessage $message): void
    {
        $this->handleCheckIn($message);
    }

    /**
     * Last chance of the day: a skipped check-in would lose the reward of the day, so the failed message is kept to be
     * retried.
     */
    protected function skipsDuringMaintenance(): bool
    {
        return false;
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message
    ): void
    {
        if (!$gameService instanceof HasHoyolabCheckInInterface) {
            return;
        }

        try {
            $checkInResult = $gameService->checkIn($accountData);
        } catch (SignInRiskException) {
            // Still unclaimed: unlike an already claimed reward, the player has something to do
            if (!$this->closeSlot($message, CheckInOutcome::problem('captcha, claim it by hand on HoYoLAB'))) {
                $this->notifyCheckInRisk($accountData);
            }

            return;
        }

        if ($this->closeSlot($message, CheckInOutcome::fromResult($checkInResult))) {
            return;
        }

        if (!$checkInResult->isAlreadySignedIn()) {
            $notification = $this->embedFactory->create($accountData->getGameProfile(), "Daily Check-In")
                ->setDescription($checkInResult->getResult())
                ->addField("Today's Reward", $checkInResult->getAwardData()?->getName() ?? "Item", icon: "🎁", inline: true)
                ->addField("Total Sign-ins", $checkInResult->getTotalSignDay(), icon: "📅", inline: true);

            $this->sendNotificationToAccountData($accountData, $notification);
        }
    }
}