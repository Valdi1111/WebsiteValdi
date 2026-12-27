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
     * Messages sent per game service class: the syncs of one game follow each other, those of different games run
     * at the same time.
     *
     * @var array<class-string<GameInterface>, int>
     */
    private array $sentPerService = [];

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
        // Reset state across long-running worker iterations
        $this->sentPerService = [];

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

        $messages = $this->monthSync->startIncompleteMonths($profile, $gameService);
        $sent = $this->sentPerService[$gameService::class] ?? 0;
        $this->sentPerService[$gameService::class] = $sent + count($messages);

        yield from DiaryMonthSync::stagger($messages, $sent);
    }
}
