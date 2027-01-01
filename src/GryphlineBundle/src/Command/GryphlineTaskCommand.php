<?php

namespace App\GryphlineBundle\Command;

use App\GamesBundle\Command\AbstractTaskCommand;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Model\Task\ManualTask;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Message\Profile\DailiesReminderProfileMessage;
use App\GryphlineBundle\Message\Profile\SkportCheckInProfileMessage;
use App\GryphlineBundle\Message\Profile\SkportMissedCheckInProfileMessage;
use App\GryphlineBundle\Message\Profile\StaminaCheckProfileMessage;
use App\GryphlineBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\GryphlineBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasAutoPullImportInterface;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\GryphlineBundle\Service\Pull\PullOperationTracker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The per-profile messages skip the feature flags and the active flag: their handlers do not check them again.
 */
#[AsCommand(
    name: 'gryphline:task',
    description: 'Run a Gryphline scheduled task now (check-in, codes, stamina, reminders, pulls sync, catalog, timeline), for every eligible profile or for given profiles'
)]
class GryphlineTaskCommand extends AbstractTaskCommand
{
    /**
     * @param array<string, array{enabled: bool, message_class: string, cron: ?string, regional: bool}> $scheduledTasks
     * @param array<string, string> $regions
     * @param ServiceLocator<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        private readonly GryphlineGameProfileRepository $profileRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly PullOperationTracker $operationTracker,
        #[AutowireLocator(services: 'gryphline.game.biz', indexAttribute: 'key')]
        private readonly ServiceLocator $locatorByGameBiz,
        #[Autowire(param: 'gryphline.tasks')]
        private readonly array $scheduledTasks,
        #[Autowire(param: 'gryphline.timezones')]
        private readonly array $regions,
    ) {
        parent::__construct();
    }

    protected function getProviderKey(): string
    {
        return 'gryphline';
    }

    protected function getProviderName(): string
    {
        return 'Gryphline';
    }

    protected function getScheduledTasks(): array
    {
        return $this->scheduledTasks;
    }

    protected function getRegions(): array
    {
        return $this->regions;
    }

    protected function getProfileRepository(): GryphlineGameProfileRepository
    {
        return $this->profileRepository;
    }

    protected function getMessageBus(): MessageBusInterface
    {
        return $this->messageBus;
    }

    protected function getManualTasks(): array
    {
        $byId = static fn (string $class): \Closure => static fn (GameProfileInterface $profile): array => [new $class((int) $profile->getId())];

        return [
            'skport_check_in' => new ManualTask(
                'SKPort daily check-in: claims the reward and notifies the result',
                $byId(SkportCheckInProfileMessage::class),
                'With --profile-id, notifies also when the reward was already claimed. Without it, one message for all the games of a user, as chosen in "Notifications"',
            ),
            'skport_missed_check_in' => new ManualTask(
                'Second check-in pass: claims the reward if it is still unclaimed',
                $byId(SkportMissedCheckInProfileMessage::class),
                'Does not notify a reward claimed before. Without --profile-id, one message for all the games of a user, as chosen in "Notifications"',
            ),
            'code_redeem' => new ManualTask(
                'Redeem codes: redeems the new codes and notifies the result',
                note: 'Batch only. Each code is sent once per profile',
            ),
            'stamina' => new ManualTask(
                'Stamina reminder: notifies when stamina is within the profile threshold',
                $byId(StaminaCheckProfileMessage::class),
                'Game notes are cached for 5 minutes',
            ),
            'dailies_reminder' => new ManualTask(
                'Dailies reminder: notifies when dailies are left',
                $byId(DailiesReminderProfileMessage::class),
            ),
            'weeklies_reminder' => new ManualTask(
                'Weeklies reminder: notifies when weeklies are left',
                $byId(WeekliesReminderProfileMessage::class),
            ),
            'sync_pulls' => new ManualTask(
                'Headhunting history sync from SKPort, one page chain per banner',
                $this->createPullsSyncMessages(...),
                'Per profile: tracked like the "Sync" button',
            ),
            'timeline_update' => new ManualTask(
                'Read the events and the banners of Arknights: Endfield for the timeline',
                note: 'Same as games:timeline:update --provider=gryphline',
            ),
            'pulls_reminder' => new ManualTask(
                'Pulls import reminder: notifies when the pulls were not imported for the days chosen in the profile (30 by default)',
                note: 'Batch only; skips the profiles with the automatic sync on, and those without a recorded import. Repeated after the same days',
            ),
            'catalog_update' => new ManualTask(
                'Rebuild the Endfield operator and weapon catalog from AkeData',
            ),
        ];
    }

    /**
     * Starts a tracked sync operation and returns the first page message of each banner (empty when the game has no
     * automatic pulls import).
     *
     * @return list<object>
     */
    private function createPullsSyncMessages(GameProfileInterface $profile): array
    {
        \assert($profile instanceof GryphlineGameProfile);

        $gameBiz = (string) $profile->getGameBiz();
        $game = $this->locatorByGameBiz->has($gameBiz) ? $this->locatorByGameBiz->get($gameBiz) : null;
        if (!$game instanceof HasAutoPullImportInterface) {
            return [];
        }

        $bannerTypes = $game->getSyncStreams();
        $operation = $this->operationTracker->startSyncOperation((int) $profile->getId(), null, PullOperationKind::AUTO_SYNC, $bannerTypes);

        return array_map(
            static fn (int|string $category): SyncPullsPageProfileMessage => new SyncPullsPageProfileMessage((int) $profile->getId(), (string) $category, null, null, (string) $operation['id']),
            array_keys($bannerTypes),
        );
    }
}
