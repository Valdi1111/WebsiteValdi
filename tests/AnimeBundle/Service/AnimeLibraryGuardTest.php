<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Event\AnimeLibraryGuardReleasedEvent;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Service\DownloadRetryPolicy;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\Tests\AnimeBundle\AnimeDownloadTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/**
 * Library guard, download locks (real flock files) and automatic retry delays.
 */
class AnimeLibraryGuardTest extends AnimeDownloadTestCase
{
    public function testGuardIsReentrant(): void
    {
        $result = $this->guard->run(fn() => $this->guard->run(fn() => $this->guard->isHeld() ? 'nested' : 'no'));

        self::assertSame('nested', $result);
        self::assertFalse($this->guard->isHeld());
    }

    public function testGuardIsReleasedAfterAnException(): void
    {
        try {
            $this->guard->run(fn() => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }

        self::assertSame('free', $this->guard->runOrFail(fn() => 'free', 0.1));
    }

    public function testTheReleaseIsToldOnceAfterTheOutermostRun(): void
    {
        // The live download events are published then, never holding the guard
        $released = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(AnimeLibraryGuardReleasedEvent::class, function () use (&$released, &$guard): void {
            $released[] = $guard->isHeld();
        });
        $guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)), null, $dispatcher);

        $guard->run(fn() => $guard->run(fn() => null));
        self::assertSame([false], $released, 'once, with the guard free');

        try {
            $guard->run(fn() => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }
        self::assertSame([false, false], $released, 'also after an exception');
    }

    public function testAFailingListenerNeverHidesTheResult(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(AnimeLibraryGuardReleasedEvent::class, fn() => throw new \RuntimeException('hub down'));
        $guard = new AnimeLibraryGuard(new LockFactory(new FlockStore($this->lockDir)), null, $dispatcher);

        self::assertSame('done', $guard->run(fn() => 'done'));
        try {
            $guard->run(fn() => throw new \DomainException('the operation failed'));
            self::fail('The exception of the operation is thrown');
        } catch (\DomainException $e) {
            self::assertSame('the operation failed', $e->getMessage());
        }
    }

    public function testWebCallersGiveUpWhenAnotherProcessHoldsTheGuard(): void
    {
        $this->holdGuard();

        $start = microtime(true);
        try {
            $this->guard->runOrFail(fn() => 'never', 0.3);
            self::fail('The guard should be busy');
        } catch (AnimeLibraryBusyException) {
            self::assertGreaterThanOrEqual(0.3, microtime(true) - $start);
        }
    }

    public function testDownloadLocksNeedTheGuard(): void
    {
        $this->expectException(\LogicException::class);
        $this->guard->isDownloadRunning(1);
    }

    public function testDownloadLockIsSeenByProbesUntilReleased(): void
    {
        $lock = $this->guard->run(fn() => $this->guard->acquireDownloadLock(5));
        self::assertNotNull($lock);

        // Another process sees it running, and cannot take it
        self::assertTrue($this->guard->run(fn() => $this->guard->isDownloadRunning(5)));
        $other = new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\FlockStore($this->lockDir))->createLock('anime.download.5', null);
        self::assertFalse($other->acquire(false));

        $lock->release();
        self::assertFalse($this->guard->run(fn() => $this->guard->isDownloadRunning(5)));
        // A probe does not keep the lock
        self::assertNotNull($this->guard->run(fn() => $this->guard->acquireDownloadLock(5)));
    }

    public function testAcquireFailsWhileAnotherProcessDownloads(): void
    {
        $this->holdDownloadLock(9);

        self::assertNull($this->guard->run(fn() => $this->guard->acquireDownloadLock(9)));
    }

    public function testRetryDelays(): void
    {
        $policy = new DownloadRetryPolicy();
        $download = $this->storedDownload(1, '1', EpisodeDownloadState::error_downloading);

        // yt-dlp failures: 5, 15, 45 minutes, then stop
        self::assertSame(300, $policy->nextDelay($download, EpisodeDownloadState::error_downloading));
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 1);
        self::assertSame(900, $policy->nextDelay($download, EpisodeDownloadState::error_downloading));
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 2);
        self::assertSame(2700, $policy->nextDelay($download, EpisodeDownloadState::error_downloading));
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 3);
        self::assertNull($policy->nextDelay($download, EpisodeDownloadState::error_downloading));

        // A manual retry starts a new streak
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 0);
        self::assertSame(300, $policy->nextDelay($download, EpisodeDownloadState::error_downloading));
    }

    public function testMissingLinkIsRetriedHourlyForADay(): void
    {
        $policy = new DownloadRetryPolicy();
        $download = $this->storedDownload(1, '1', EpisodeDownloadState::error_starting);
        for ($i = 1; $i <= 23; $i++) {
            $this->addStoredAttempt($download, EpisodeDownloadState::error_starting, $i);
        }
        self::assertSame(3600, $policy->nextDelay($download, EpisodeDownloadState::error_starting), '24th retry');

        $this->addStoredAttempt($download, EpisodeDownloadState::error_starting, 24);
        self::assertNull($policy->nextDelay($download, EpisodeDownloadState::error_starting));
    }

    public function testADifferentFailureStartsItsOwnSchedule(): void
    {
        $policy = new DownloadRetryPolicy();
        // Link missing twice, then found: the download itself fails
        $download = $this->storedDownload(1, '1', EpisodeDownloadState::error_downloading, attemptStates: [EpisodeDownloadState::error_starting]);
        $this->addStoredAttempt($download, EpisodeDownloadState::error_starting, 1);
        $this->addStoredAttempt($download, EpisodeDownloadState::error_downloading, 2);

        self::assertSame(300, $policy->nextDelay($download, EpisodeDownloadState::error_downloading));
    }
}
