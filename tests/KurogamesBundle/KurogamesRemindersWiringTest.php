<?php

namespace App\Tests\KurogamesBundle;

use App\KurogamesBundle\MessageHandler\Batch\CodeRedeemBatchHandler;
use App\KurogamesBundle\MessageHandler\Batch\TokenRefreshBatchHandler;
use App\KurogamesBundle\MessageHandler\Profile\CodeRedeemProfileHandler;
use App\KurogamesBundle\Service\WutheringWavesService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * What the container gives the reminders: the notes cache and the session of the game service (setter injection),
 * and a pool of notified codes and accounts that never forgets.
 */
class KurogamesRemindersWiringTest extends KernelTestCase
{
    public function testGameServiceGetsItsNotesCacheAndSession(): void
    {
        $service = static::getContainer()->get(WutheringWavesService::class);

        $this->assertSame(static::getContainer()->get('kurogames.notes.cache'), $service->getNotesCache());
        foreach (['notesSessionService', 'notesSdkClient', 'notesClock'] as $property) {
            $this->assertNotNull((new \ReflectionProperty(WutheringWavesService::class, $property))->getValue($service), $property);
        }
    }

    public function testNotifiedCodesAndAccountsShareAPoolWithoutExpiry(): void
    {
        $container = static::getContainer();
        $pool = $container->get('kurogames.code_notifications.cache');

        foreach ([CodeRedeemBatchHandler::class, CodeRedeemProfileHandler::class, TokenRefreshBatchHandler::class] as $handler) {
            $this->assertSame($pool, (new \ReflectionProperty($handler, 'cache'))->getValue($container->get($handler)), $handler);
        }
        // A code can stay active for years: an expiry would notify it again
        $adapter = $pool instanceof TraceableAdapter ? $pool->getPool() : $pool;
        $this->assertInstanceOf(AbstractAdapter::class, $adapter);
        $this->assertSame(0, (new \ReflectionProperty(AbstractAdapter::class, 'defaultLifetime'))->getValue($adapter));
    }
}
