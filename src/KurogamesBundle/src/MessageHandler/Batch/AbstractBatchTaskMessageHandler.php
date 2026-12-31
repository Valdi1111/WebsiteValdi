<?php

namespace App\KurogamesBundle\MessageHandler\Batch;

use App\GamesBundle\Message\FeatureFlagMessageInterface;
use App\GamesBundle\Message\ProfileTaskMessageInterface;
use App\GamesBundle\Message\RegionalTaskMessageInterface;
use App\GamesBundle\Message\TaskMessageInterface;
use App\GamesBundle\Model\Task\ProfileSpacing;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Fans a scheduled task out to one message per eligible game profile: active, with the feature flag of the task
 * on and, for a regional task, in the server region of the message (the region key stored in parsedTimezone).
 *
 * @template T of TaskMessageInterface
 */
abstract class AbstractBatchTaskMessageHandler
{
    public function __construct(
        protected readonly KurogamesGameProfileRepository $gameProfileRepository,
        protected readonly MessageBusInterface $messageBus,
        #[Target('kurogames')]
        protected readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return iterable<ProfileTaskMessageInterface>
     */
    abstract protected function createProfileMessages(int $gameProfileId, string $gameBiz): iterable;

    /**
     * @param T $message
     */
    protected function dispatchBatch(TaskMessageInterface $message): void
    {
        $timezone = $message instanceof RegionalTaskMessageInterface ? $message->getTimezone() : null;
        $featureField = $message instanceof FeatureFlagMessageInterface ? $message->getFeatureFlagField() : null;

        $gameProfiles = $this->gameProfileRepository->findEligibleProfileIds($featureField, timezone: $timezone);

        $this->logger->info(\sprintf(
            'Batch [%s]: dispatching tasks for %d eligible profile(s)%s.',
            static::class,
            \count($gameProfiles),
            null !== $timezone ? " in region [{$timezone}]" : ''
        ));

        $dispatchedCount = 0;
        $spacing = new ProfileSpacing();
        foreach ($gameProfiles as $profile) {
            $stamps = $spacing->next($profile['gameBiz']);
            foreach ($this->createProfileMessages($profile['id'], $profile['gameBiz']) as $task) {
                $this->messageBus->dispatch($task, $stamps);
                ++$dispatchedCount;
            }
        }

        $this->logger->info(\sprintf('Batch [%s] completed. Dispatched %d individual message(s).', static::class, $dispatchedCount));
    }
}
