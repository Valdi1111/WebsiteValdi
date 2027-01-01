<?php

namespace App\KurogamesBundle\Command;

use App\GamesBundle\Command\AbstractTaskCommand;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Task\ManualTask;
use App\KurogamesBundle\Message\Profile\CodeRedeemProfileMessage;
use App\KurogamesBundle\Message\Profile\DailiesReminderProfileMessage;
use App\KurogamesBundle\Message\Profile\StaminaCheckProfileMessage;
use App\KurogamesBundle\Message\Profile\WeekliesReminderProfileMessage;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every task of the schedule is described here. The reminders and the code notification also run for given
 * profiles; the token refresh (per account) and the catalog update only run as a batch.
 */
#[AsCommand(
    name: 'kurogames:task',
    description: 'Run a Kuro Games scheduled task now (stamina, reminders, codes, token refresh, catalog, timeline), for every eligible profile or for given profiles'
)]
class KurogamesTaskCommand extends AbstractTaskCommand
{
    /**
     * @param array<string, array{enabled: bool, message_class: string, cron: ?string, regional: bool}> $scheduledTasks
     * @param array<string, string>                                                                                   $regions
     */
    public function __construct(
        private readonly KurogamesGameProfileRepository $profileRepository,
        private readonly MessageBusInterface $messageBus,
        #[Autowire(param: 'kurogames.tasks')]
        private readonly array $scheduledTasks,
        #[Autowire(param: 'kurogames.timezones')]
        private readonly array $regions,
    ) {
        parent::__construct();
    }

    protected function getProviderKey(): string
    {
        return 'kurogames';
    }

    protected function getProviderName(): string
    {
        return 'Kuro Games';
    }

    protected function getScheduledTasks(): array
    {
        return $this->scheduledTasks;
    }

    protected function getRegions(): array
    {
        return $this->regions;
    }

    protected function getProfileRepository(): KurogamesGameProfileRepository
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
            'stamina' => new ManualTask(
                'Stamina reminder: notifies when the Waveplates are within the profile threshold',
                $byId(StaminaCheckProfileMessage::class),
                'Role data is cached for 5 minutes and is the last save of the game server',
            ),
            'dailies_reminder' => new ManualTask(
                'Dailies reminder: notifies when the daily activity is not complete',
                $byId(DailiesReminderProfileMessage::class),
            ),
            'weeklies_reminder' => new ManualTask(
                'Weeklies reminder: notifies when weekly boss challenges are left',
                $byId(WeekliesReminderProfileMessage::class),
            ),
            'code_redeem' => new ManualTask(
                'Redeem codes: notifies the new codes, to redeem in game',
                $byId(CodeRedeemProfileMessage::class),
                'Each code is notified once per profile',
            ),
            'token_refresh' => new ManualTask(
                'Renews the Kuro session of the accounts whose access token expires within 24 hours',
                null,
                'Per account: notifies a lost session ("log in again") and its recovery, once each',
            ),
            'catalog_update' => new ManualTask(
                'Rebuild the Wuthering Waves catalog from nanoka (items) and irminsul.gg (banners)',
            ),
            'timeline_update' => new ManualTask(
                'Read the events and banners of Wuthering Waves for the timeline',
                note: 'Same as games:timeline:update --provider=kurogames',
            ),
            'pulls_reminder' => new ManualTask(
                'Pulls import reminder: notifies when the pulls were not imported for the days chosen in the profile (30 by default)',
                note: 'Batch only; skips the profiles without a recorded import. Repeated after the same days',
            ),
        ];
    }
}
