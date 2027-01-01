<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\KurogamesBundle\Message\Profile\CodeRedeemProfileMessage;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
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

    private CacheItemPoolInterface $cache;

    #[Required]
    public function setRedeemCodeNotifier(
        RedeemCodeNotifier $notifier,
        #[Target('kurogames.code_notifications.cache')]
        CacheItemPoolInterface $cache,
    ): void {
        $this->notifier = $notifier;
        $this->cache = $cache;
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

        $this->notifier->notifyProfiles($this->cache, $gameService, [$accountData->getGameProfile()], $this->notifier->fetchCodes($gameService));
    }
}
