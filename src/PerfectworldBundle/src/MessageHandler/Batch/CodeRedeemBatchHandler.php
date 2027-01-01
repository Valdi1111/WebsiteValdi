<?php

namespace App\PerfectworldBundle\MessageHandler\Batch;

use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\PerfectworldBundle\Message\Batch\CodeRedeemBatchMessage;
use App\PerfectworldBundle\Model\Game\GameInterface;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * "code_redeem" task: tells the active profiles with the "code_redeem" setting on about the codes they have not seen
 * (rules and first run: ManualCodeNotifier). The Perfect World login is not used, so an expired one changes nothing.
 */
#[AsMessageHandler]
class CodeRedeemBatchHandler
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly PerfectworldGameProfileRepository $gameProfileRepository,
        #[AutowireLocator(services: 'perfectworld.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly RedeemCodeNotifier $notifier,
        #[Target('perfectworld.code_notifications.cache')]
        private readonly CacheItemPoolInterface $cache,
        #[Target('perfectworld')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(CodeRedeemBatchMessage $message): void
    {
        $this->notifier->notifyGames(
            $this->locatorByGameBiz,
            fn (string $gameBiz): array => $this->gameProfileRepository->findBy(['active' => true, $message->getFeatureFlagField() => true, 'gameBiz' => $gameBiz]),
            $this->cache,
            $this->logger,
        );
    }
}
