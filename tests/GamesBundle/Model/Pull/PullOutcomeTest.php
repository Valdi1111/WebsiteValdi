<?php

namespace App\Tests\GamesBundle\Model\Pull;

use App\GamesBundle\Model\Pull\PullOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PullOutcomeTest extends TestCase
{
    #[DataProvider('provideFlags')]
    public function testTheOutcomeFollowsTheFlagsOfTheSAndOfTheOneBeforeIt(?bool $isUp, ?bool $previousIsUp, ?PullOutcome $expected): void
    {
        self::assertSame($expected, PullOutcome::of($isUp, $previousIsUp));
    }

    /**
     * @return iterable<string, array{?bool, ?bool, ?PullOutcome}>
     */
    public static function provideFlags(): iterable
    {
        yield 'featured after a featured one' => [true, true, PullOutcome::Win];
        yield 'featured after a miss' => [true, false, PullOutcome::Guarantee];
        yield 'featured with nothing known before' => [true, null, null];
        yield 'miss after a featured one' => [false, true, PullOutcome::Loss];
        yield 'miss with nothing known before' => [false, null, PullOutcome::Loss];
        yield 'unknown flag' => [null, false, null];
    }
}
