<?php

namespace App\Tests\KurogamesBundle\Service\Catalog;

use App\GamesBundle\Service\PullItemIconResolverManager;
use App\KurogamesBundle\Command\WwCatalogUpdateCommand;
use App\KurogamesBundle\Message\Batch\WwCatalogUpdateMessage;
use App\KurogamesBundle\MessageHandler\Batch\WwCatalogUpdateHandler;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\WutheringWavesService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Container wiring of the catalog: weekly task, console command, cache pool and icon resolver. Nothing is fetched.
 */
class WwCatalogWiringTest extends KernelTestCase
{
    public function testCatalogUpdateIsConfiguredWeekly(): void
    {
        $container = static::getContainer();

        $this->assertTrue($container->getParameter('kurogames.task.catalog_update.enabled'));
        $this->assertSame('0 6 * * 1', $container->getParameter('kurogames.task.catalog_update.cron'));
        $this->assertSame(WwCatalogUpdateMessage::class, $container->getParameter('kurogames.task.catalog_update.message_class'));
        $this->assertFalse($container->getParameter('kurogames.task.catalog_update.regional'));
    }

    public function testCatalogServicesAreWired(): void
    {
        $container = static::getContainer();

        $this->assertInstanceOf(WwCatalog::class, $container->get(WwCatalog::class));
        $this->assertInstanceOf(WwCatalogUpdateHandler::class, $container->get(WwCatalogUpdateHandler::class));
        $this->assertSame('kurogames:ww-catalog:update', $container->get(WwCatalogUpdateCommand::class)->getName());
    }

    public function testIconResolverIsRegisteredForWutheringWaves(): void
    {
        $manager = static::getContainer()->get(PullItemIconResolverManager::class);

        $this->assertTrue($manager->supportsGameBiz(WutheringWavesService::GAME_BIZ));
        $this->assertTrue($manager->supportsGameService(WutheringWavesService::class));
    }
}
