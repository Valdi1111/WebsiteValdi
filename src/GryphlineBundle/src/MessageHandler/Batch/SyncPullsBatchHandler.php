<?php

namespace App\GryphlineBundle\MessageHandler\Batch;

use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GryphlineBundle\Message\Batch\SyncPullsBatchMessage;
use App\GryphlineBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasAutoPullImportInterface;
use App\GryphlineBundle\Service\Pull\PullOperationTracker;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * @implements AbstractBatchTaskMessageHandler<SyncPullsBatchMessage>
 */
#[AsMessageHandler]
class SyncPullsBatchHandler extends AbstractBatchTaskMessageHandler
{
    /**
     * @var ServiceCollectionInterface<GameInterface>|null
     */
    private ?ServiceCollectionInterface $locatorByGameBiz = null;

    private ?PullOperationTracker $operationTracker = null;

    #[Required]
    public function setLocatorByGameBiz(
        #[AutowireLocator(services: 'gryphline.game.biz', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameBiz
    ): void {
        $this->locatorByGameBiz = $locatorByGameBiz;
    }

    #[Required]
    public function setOperationTracker(PullOperationTracker $operationTracker): void
    {
        $this->operationTracker = $operationTracker;
    }

    public function __invoke(SyncPullsBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, string $gameBiz): iterable
    {
        if (!$this->locatorByGameBiz || !$this->locatorByGameBiz->has($gameBiz)) {
            $this->logger->warning(sprintf(
                '[%s] No game service for game_biz "%s" (Profile ID: %d). Skipping.',
                static::class,
                $gameBiz,
                $gameProfileId
            ));
            return;
        }

        $gameService = $this->locatorByGameBiz->get($gameBiz);
        if (!$gameService instanceof HasAutoPullImportInterface) {
            return;
        }

        $bannerTypes = $gameService->getSyncStreams();
        $categories = array_keys($bannerTypes);

        $operationId = null;
        if ($this->operationTracker !== null && $bannerTypes !== []) {
            $operation = $this->operationTracker->startSyncOperation(
                $gameProfileId,
                null,
                PullOperationKind::SCHEDULED_SYNC,
                $bannerTypes
            );
            $operationId = (string) $operation['id'];
        }

        foreach ($categories as $category) {
            yield new SyncPullsPageProfileMessage(
                $gameProfileId,
                $category,
                null,
                null,
                $operationId
            );
        }
    }
}
