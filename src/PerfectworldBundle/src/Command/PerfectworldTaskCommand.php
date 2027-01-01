<?php

namespace App\PerfectworldBundle\Command;

use App\GamesBundle\Command\AbstractTaskCommand;
use App\GamesBundle\Model\Task\ManualTask;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Neverness to Everness has no web API for check-in, notes or pull sync: the tasks are the code notification, the item
 * catalog, the timeline and the pulls import reminder. None of them runs for given profiles (--profile-id).
 * Profiles are refreshed by perfectworld:fetch-game-profiles.
 */
#[AsCommand(
    name: 'perfectworld:task',
    description: 'Run a Perfect World scheduled task now (codes, item catalog, timeline, pulls import reminder)'
)]
class PerfectworldTaskCommand extends AbstractTaskCommand
{
    /**
     * @param array<string, array{enabled: bool, message_class: string, cron: ?string, regional: bool}> $scheduledTasks
     * @param array<string, string> $regions
     */
    public function __construct(
        private readonly PerfectworldGameProfileRepository $profileRepository,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(param: 'perfectworld.tasks')]
        private readonly array $scheduledTasks,
        #[Autowire(param: 'perfectworld.timezones')]
        private readonly array $regions,
    ) {
        parent::__construct();
    }

    protected function getProviderKey(): string
    {
        return 'perfectworld';
    }

    protected function getProviderName(): string
    {
        return 'Perfect World';
    }

    protected function getScheduledTasks(): array
    {
        return $this->scheduledTasks;
    }

    protected function getRegions(): array
    {
        return $this->regions;
    }

    protected function getProfileRepository(): PerfectworldGameProfileRepository
    {
        return $this->profileRepository;
    }

    protected function getMessageBus(): MessageBusInterface
    {
        return $this->messageBus;
    }

    protected function getManualTasks(): array
    {
        return [
            'code_redeem' => new ManualTask(
                'Redeem codes: notifies the new codes, to redeem in game',
                note: 'Batch only. Each code is notified once per profile',
            ),
            'catalog_update' => new ManualTask(
                'Rebuild the Neverness to Everness item catalog from NTE_Assets and backfill the stored pulls',
                note: 'Same as perfectworld:nte-catalog:update, which also takes a --ref',
            ),
            'timeline_update' => new ManualTask(
                'Read the events and banners of Neverness to Everness for the timeline',
                note: 'Same as games:timeline:update --provider=perfectworld',
            ),
            'pulls_reminder' => new ManualTask(
                'Pulls import reminder: notifies when the pulls were not imported for the days chosen in the profile (30 by default)',
                note: 'Batch only; skips the profiles without a recorded import. Repeated after the same days',
            ),
        ];
    }
}
