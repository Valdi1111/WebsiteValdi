<?php

namespace App\Tests\KurogamesBundle;

use App\KurogamesBundle\MessageHandler\Batch\TokenRefreshBatchHandler;
use App\KurogamesBundle\Service\WutheringWavesService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * What the container gives the reminders: the notes cache and the session of the game service (setter injection),
 * and a pool of notified accounts that never forgets.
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

    public function testNotifiedAccountsAreInAPoolWithoutExpiry(): void
    {
        $container = static::getContainer();
        $pool = $container->get('games.reminders.cache');

        $this->assertSame($pool, (new \ReflectionProperty(TokenRefreshBatchHandler::class, 'cache'))->getValue($container->get(TokenRefreshBatchHandler::class)));
        // The other providers use the same pool
        $this->assertSame('kurogames_token_failure_notified_7', TokenRefreshBatchHandler::getFailureNotifiedKey(7));
        // An account can wait for a new login for months: an expiry would notify it again
        $adapter = $pool instanceof TraceableAdapter ? $pool->getPool() : $pool;
        $this->assertInstanceOf(AbstractAdapter::class, $adapter);
        $this->assertSame(0, (new \ReflectionProperty(AbstractAdapter::class, 'defaultLifetime'))->getValue($adapter));
    }
}
