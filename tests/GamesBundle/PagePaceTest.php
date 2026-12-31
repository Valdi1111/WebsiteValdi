<?php

namespace App\Tests\GamesBundle;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The pages of the pulls and of the diary have no delay of their own: the rate limiter of their transport is the only
 * thing that keeps the requests to a game apart, whoever asked for them.
 */
class PagePaceTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function queues(): iterable
    {
        yield 'HoYoverse pulls' => ['hoyoverse_pulls'];
        yield 'HoYoverse diary' => ['hoyoverse_diary'];
        yield 'Gryphline pulls' => ['gryphline_pulls'];
        yield 'Kuro Games pulls' => ['kurogames_pulls'];
    }

    #[DataProvider('queues')]
    public function testTheQueueHasARateLimiter(string $queue): void
    {
        $limiters = static::getContainer()->get('messenger.rate_limiter_locator');

        self::assertTrue($limiters->has($queue));
        $limiter = $limiters->get($queue)->create('test_' . bin2hex(random_bytes(4)));
        self::assertTrue($limiter->consume()->isAccepted());
        $wait = $limiter->reserve()->getWaitDuration();
        self::assertGreaterThan(0.5, $wait);
        self::assertLessThanOrEqual(2.0, $wait);
    }

    #[DataProvider('queues')]
    public function testNoOtherQueueSlowsTheWorkerDown(string $queue): void
    {
        // Batches and cached notes share this one with the other providers
        self::assertFalse(static::getContainer()->get('messenger.rate_limiter_locator')->has(explode('_', $queue)[0]));
    }
}
