<?php

namespace App\GryphlineBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * "code_redeem" task: tells the active profiles with the "code_redeem" setting on about the codes they have not seen
 * (rules and first run: ManualCodeNotifier).
 */
#[AsMessageHandler]
class CodeRedeemBatchHandler
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly GryphlineGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'gryphline.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly RedeemCodeNotifier $notifier,
        #[Target('gryphline.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        #[Target('gryphline')]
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
