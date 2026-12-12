<?php

namespace App\Tests\AnimeBundle\Service\Live;

use App\AnimeBundle\Service\Live\DownloadChangeCollector;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The change collector is a Doctrine listener of the real entity manager: an attribute of a class that does not exist
 * is ignored by PHP without a word, and the unit tests call the listener directly, so only the container can tell.
 */
class DownloadChangeCollectorRegistrationTest extends KernelTestCase
{
    public function testItListensToTheFlushesOfTheEntityManager(): void
    {
        $eventManager = static::getContainer()->get(EntityManagerInterface::class)->getEventManager();

        foreach ([Events::onFlush, Events::postFlush, Events::onClear] as $event) {
            $listeners = array_filter($eventManager->getListeners($event), static fn(object $l) => $l instanceof DownloadChangeCollector);
            self::assertCount(1, $listeners, $event);
        }
    }
}
