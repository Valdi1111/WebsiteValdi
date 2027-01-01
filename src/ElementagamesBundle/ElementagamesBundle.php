<?php

namespace App\ElementagamesBundle;

use App\ElementagamesBundle\Message\Batch\PullsReminderBatchMessage;
use App\ElementagamesBundle\Message\Batch\SessionKeepAliveMessage;
use App\ElementagamesBundle\Message\Batch\SpCatalogUpdateMessage;
use App\ElementagamesBundle\Message\Batch\TimelineUpdateMessage;
use App\GamesBundle\DependencyInjection\GameTasksConfiguration;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Elementa Games provider (currently Silver Palace) for the unified games frontend.
 */
class ElementagamesBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return dirname(__DIR__ . '/src');
    }

    public function prependExtension(ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('./config/packages/');
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $configurator->import('./config/services.yaml');

        // No regional task: the schedule only needs the (empty) timezone map
        $configurator->parameters()->set('elementagames.timezones', []);
        GameTasksConfiguration::registerTaskParameters($configurator, $container, 'elementagames', $config['tasks'] ?? []);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $tasksNode = $definition->rootNode()
            ->children()
                ->arrayNode('tasks')
                    ->addDefaultsIfNotSet()
                    ->children();

        GameTasksConfiguration::addTaskNode($tasksNode, 'session_keep_alive', SessionKeepAliveMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'catalog_update', SpCatalogUpdateMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'pulls_reminder', PullsReminderBatchMessage::class);
        GameTasksConfiguration::addTaskNode($tasksNode, 'timeline_update', TimelineUpdateMessage::class);

        $tasksNode->end()->end();
    }
}
