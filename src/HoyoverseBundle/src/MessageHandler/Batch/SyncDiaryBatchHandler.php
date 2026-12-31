<?php

namespace App\HoyoverseBundle\MessageHandler\Batch;

use App\HoyoverseBundle\Message\Batch\SyncDiaryBatchMessage;
use App\HoyoverseBundle\Model\Game\GameInterface;
use App\HoyoverseBundle\Model\Game\HasDiaryInterface;
use App\HoyoverseBundle\Service\Diary\DiaryMonthSync;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * @implements AbstractBatchTaskMessageHandler<SyncDiaryBatchMessage>
 */
#[AsMessageHandler]
class SyncDiaryBatchHandler extends AbstractBatchTaskMessageHandler
{
    /**
     * @var ServiceCollectionInterface<GameInterface>|null
     */
    private ?ServiceCollectionInterface $locatorByGameId = null;

    private DiaryMonthSync $monthSync;

    #[Required]
    public function setLocatorByGameId(
        #[AutowireLocator(services: 'hoyoverse.game.id', indexAttribute: 'key')]
        ServiceCollectionInterface $locatorByGameId
    ): void
    {
        $this->locatorByGameId = $locatorByGameId;
    }

    #[Required]
    public function setMonthSync(DiaryMonthSync $monthSync): void
    {
        $this->monthSync = $monthSync;
    }

    public function __invoke(SyncDiaryBatchMessage $message): void
    {
        $this->dispatchBatch($message);
    }

    protected function createProfileMessages(int $gameProfileId, int $gameId): iterable
    {
        if (!$this->locatorByGameId->has($gameId)) {
            $this->logger->warning(sprintf(
                '[%s] No game service for game_id "%d" (Profile ID: %d). Skipping.',
                static::class,
                $gameId,
                $gameProfileId
            ));
            return;
        }

        $gameService = $this->locatorByGameId->get($gameId);
        $profile = $this->gameProfileRepository->find($gameProfileId);
        if (!$gameService instanceof HasDiaryInterface || $profile === null) {
            return;
        }

        yield from $this->monthSync->startIncompleteMonths($profile, $gameService);
    }
}
