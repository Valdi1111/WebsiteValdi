<?php

namespace App\KurogamesBundle;

use App\GamesBundle\DependencyInjection\GameTasksConfiguration;
use App\KurogamesBundle\Message\Batch\CodeRedeemBatchMessage;
use App\KurogamesBundle\Message\Batch\DailiesReminderBatchMessage;
use App\KurogamesBundle\Message\Batch\PullsReminderBatchMessage;
use App\KurogamesBundle\Message\Batch\StaminaCheckBatchMessage;
use App\KurogamesBundle\Message\Batch\TimelineUpdateMessage;
use App\KurogamesBundle\Message\Batch\TokenRefreshBatchMessage;
use App\KurogamesBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\KurogamesBundle\Message\Batch\WwCatalogUpdateMessage;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Kuro Games provider (currently Wuthering Waves) for the unified games frontend.
 */
class KurogamesBundle extends AbstractBundle
{
    /**
     * Region key (as returned by the launcher role list) => default timezone of its regional tasks.
     * The servers use fixed offsets without DST.
     */
    public const array DEFAULT_TIMEZONES = [
        'America' => 'Etc/GMT+5',
        'Europe' => 'Etc/GMT-1',
        'Asia' => 'Etc/GMT-8',
        'HMT' => 'Etc/GMT-8',
        'SEA' => 'Etc/GMT-8',
    ];

    public function getPath(): string
    {
        return dirname(__DIR__.'/src');
    }

    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('./config/packages/');
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        // Load services
        $configurator->import('./config/services.yaml');

        // Load parameters
        $configurator->parameters()->set('kurogames.timezones', $config['timezones'] ?? []);
        foreach ($config['timezones'] ?? [] as $region => $timezone) {
            $configurator->parameters()->set('kurogames.timezone.'.$region, $timezone);
        }

        GameTasksConfiguration::registerTaskParameters($configurator, $container, 'kurogames', $config['tasks'] ?? []);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $timezonesNode = $definition->rootNode()
            ->children()
                ->arrayNode('timezones')
                    ->normalizeKeys(false)
                    ->addDefaultsIfNotSet()
                    ->children();

        foreach (self::DEFAULT_TIMEZONES as $region => $timezone) {
            $timezonesNode->stringNode($region)->cannotBeEmpty()->defaultValue($timezone)->end();
        }

        $tasksNode = $timezonesNode
                    ->end()
                ->end()
                ->arrayNode('tasks')
                    ->addDefaultsIfNotSet()
                    ->children();

        // 1. Global tasks
        GameTasksConfiguration::addTaskNode($tasksNode, 'stamina', StaminaCheckBatchMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'code_redeem', CodeRedeemBatchMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'token_refresh', TokenRefreshBatchMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'catalog_update', WwCatalogUpdateMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'pulls_reminder', PullsReminderBatchMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'timeline_update', TimelineUpdateMessage::class);

        // 2. Regional tasks (regional = true)
        GameTasksConfiguration::addTaskNode($tasksNode, 'dailies_reminder', DailiesReminderBatchMessage::class, regional: true);
        GameTasksConfiguration::addTaskNode($tasksNode, 'weeklies_reminder', WeekliesReminderBatchMessage::class, regional: true);

        $tasksNode->end()->end();
    }
}
