<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\KurogamesBundle\Message\Profile\CodeRedeemProfileMessage;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use App\KurogamesBundle\Service\Code\RedeemCodeNotifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Code notification of one profile (kurogames:task code_redeem --profile-id): same rules as the batch, so a code
 * the profile was already told about is not sent again.
 *
 * @extends AbstractProfileTaskMessageHandler<CodeRedeemProfileMessage>
 */
#[AsMessageHandler]
class CodeRedeemProfileHandler extends AbstractProfileTaskMessageHandler
{
    private RedeemCodeNotifier $notifier;

    #[Required]
    public function setRedeemCodeNotifier(RedeemCodeNotifier $notifier): void
    {
        $this->notifier = $notifier;
    }

    public function __invoke(CodeRedeemProfileMessage $message): void
    {
        $this->handleProfile($message);
    }

    protected function processProfile(
        GameInterface $gameService,
        RuntimeAccountData $accountData,
        ProfileTaskMessageInterface $message,
    ): void {
        if (!$gameService instanceof HasCodeNotificationsInterface) {
            return;
        }

        $this->notifier->notifyProfiles($gameService, [$accountData->getGameProfile()], $this->notifier->fetchCodes($gameService));
    }
}
