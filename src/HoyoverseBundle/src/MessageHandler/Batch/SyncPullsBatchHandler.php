<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\HoyoverseBundle\Message\Batch\SyncPullsBatchMessage;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasStokenPullImportInterface;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\HoyoverseBundle\Service\HoyolabCookieUtilsService;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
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
    private ?ServiceCollectionInterface $locatorByGameId = null;

    private ?PullOperationTracker $operationTracker = null;

    private HoyolabCookieUtilsService $cookieUtils;

    #[Required]
    public function setLocatorByGameId(
        #[AutowireLocator(services: 'hoyoverse.game.id', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameId
    ): void {
        $this->locatorByGameId = $locatorByGameId;
    }

    #[Required]
    public function setOperationTracker(PullOperationTracker $operationTracker): void
    {
        $this->operationTracker = $operationTracker;
    }

    #[Required]
    public function setCookieUtils(HoyolabCookieUtilsService $cookieUtils): void
    {
        $this->cookieUtils = $cookieUtils;
    }

    public function __invoke(SyncPullsBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, int $gameId): iterable
    {
        if (!$this->locatorByGameId || !$this->locatorByGameId->has($gameId)) {
            $this->logger->warning(sprintf(
                '[%s] No game service for game_id "%d" (Profile ID: %d). Skipping.',
                static::class,
                $gameId,
                $gameProfileId
            ));
            return;
        }

        $gameService = $this->locatorByGameId->get($gameId);
        // Only profiles whose game service supports automated server-side SToken pull import can run unattended
        if (!$gameService instanceof HasStokenPullImportInterface) {
            return;
        }

        // Without stoken_v2 there is no authkey: the profile card says so, and pulls_reminder reminds the player
        if (!$this->cookieUtils->canAutoRenew($this->gameProfileRepository->find($gameProfileId)?->getAccount()?->getCookie())) {
            return;
        }

        $banners = $gameService->getGachaConfig()->getBannerTypes();

        $operationId = null;
        if ($this->operationTracker !== null && $banners !== []) {
            $operation = $this->operationTracker->startSyncOperation(
                $gameProfileId,
                null,
                PullOperationKind::SCHEDULED_SYNC,
                $banners
            );
            $operationId = (string) $operation['id'];
        }

        foreach (array_keys($banners) as $gachaType) {
            yield new SyncPullsPageProfileMessage(
                $gameProfileId,
                (string) $gachaType,
                '0',
                null,
                [],
                $operationId
            );
        }
    }
}
