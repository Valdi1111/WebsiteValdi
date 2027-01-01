<?php

namespace App\GryphlineBundle\MessageHandler\Batch;

use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Exception\RedeemCodesException;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage;
use App\GryphlineBundle\Message\Profile\CodeRedeemProfileMessage;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasCodeRedemptionInterface;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\Code\RedemptionQueue;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * "code_redeem" task: reads the active codes once, then sends one message per active profile with the "code_redeem"
 * setting on that has new ones, unless it has a message in the queue.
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
        private readonly RedeemCodeNotifier $codes,
        private readonly RedeemedCodes $redeemedCodes,
        private readonly RedemptionQueue $queue,
        private readonly MessageBusInterface $messageBus,
        #[Target('gryphline')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(CodeRedeemBatchMessage $message): void
    {
        foreach ($this->locatorByGameBiz as $gameBiz => $game) {
            if (!$game instanceof HasCodeRedemptionInterface) {
                continue;
            }

            $profiles = $this->gameProfileRepository->findEligibleProfiles($message->getFeatureFlagField(), gameBiz: (string) $gameBiz);
            if ($profiles === []) {
                continue;
            }

            try {
                $codes = array_map(static fn (GameCode $code): RedeemCode => $code->toRedeemCode(), $this->codes->readCodes($game, $profiles[0]));
            } catch (RedeemCodesException $e) {
                $this->logger->warning(sprintf('Could not read the redeem codes of "%s": %s', $gameBiz, $e->getMessage()));
                continue;
            }

            foreach ($profiles as $profile) {
                $profileId = (int) $profile->getId();
                $newCodes = $this->redeemedCodes->findOpen($profile, $codes);
                if ($newCodes === [] || $this->queue->has($profileId)) {
                    continue;
                }
                $this->queue->add($profileId);
                $this->messageBus->dispatch(new CodeRedeemProfileMessage($profileId, $newCodes));
            }
        }
    }
}
