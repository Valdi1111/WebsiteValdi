<?php

namespace App\ElementagamesBundle\Command;

use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\GamesBundle\Command\AbstractTaskCommand;
use App\GamesBundle\Model\Task\ManualTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Silver Palace has no web API for check-in, notes or pull sync: the schedule keeps the account sessions alive,
 * rebuilds the item catalog, reads the timeline and sends the pulls import reminders. Profiles are refreshed by elementagames:fetch-game-profiles.
 */
#[AsCommand(
    name: 'elementagames:task',
    description: 'Run an Elementa Games scheduled task now (session keep-alive, catalog, timeline, pulls reminder)'
)]
class ElementagamesTaskCommand extends AbstractTaskCommand
{
    /**
     * @param array<string, array{enabled: bool, message_class: string, cron: ?string, regional: bool}> $scheduledTasks
     * @param array<string, string> $regions
     */
    public function __construct(
        private readonly ElementagamesGameProfileRepository $profileRepository,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(param: 'elementagames.tasks')]
        private readonly array $scheduledTasks,
        #[Autowire(param: 'elementagames.timezones')]
        private readonly array $regions,
    ) {
        parent::__construct();
    }

    protected function getProviderKey(): string
    {
        return 'elementagames';
    }

    protected function getProviderName(): string
    {
        return 'Elementa Games';
    }

    protected function getScheduledTasks(): array
    {
        return $this->scheduledTasks;
    }

    protected function getRegions(): array
    {
        return $this->regions;
    }

    protected function getProfileRepository(): ElementagamesGameProfileRepository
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
            'session_keep_alive' => new ManualTask(
                'Renew the 30-day session of every Elementa Games account (fetchCurrentToken)',
                note: 'Each run adds a row to the login history of every account on Elementa: the schedule runs it weekly',
            ),
            'catalog_update' => new ManualTask(
                'Rebuild the Silver Palace item catalog (icons and artworks) from sp.everness.info',
            ),
            'timeline_update' => new ManualTask(
                'Read the events and banners of Silver Palace for the timeline',
                note: 'Same as games:timeline:update --provider=elementagames',
            ),
            'pulls_reminder' => new ManualTask(
                'Pulls import reminder: notifies when the pulls were not imported for the days chosen in the profile (30 by default)',
                note: 'Batch only; skips the profiles without a recorded import. Repeated after the same days',
            ),
        ];
    }
}
