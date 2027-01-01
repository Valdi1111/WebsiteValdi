<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\KurogamesBundle\Message\Batch\CodeRedeemBatchMessage;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * "code_redeem" task: tells the active profiles with the "code_redeem" setting on about the codes they have not seen
 * (rules and first run: ManualCodeNotifier). Kuro has no web redemption for the global accounts.
 */
#[AsMessageHandler]
class CodeRedeemBatchHandler
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly KurogamesGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'kurogames.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly RedeemCodeNotifier $notifier,
        #[Target('kurogames.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        #[Target('kurogames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(CodeRedeemBatchMessage $message): void
    {
        $this->notifier->notifyGames(
            $this->locatorByGameBiz,
            fn (string $gameBiz): array => $this->gameProfileRepository->findEligibleProfiles($message->getFeatureFlagField(), gameBiz: $gameBiz),
            $this->cache,
            $this->logger,
        );
    }
}
