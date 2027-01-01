<?php

namespace App\Tests\GamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use PHPUnit\Framework\TestCase;

class TimelineDateTest extends TestCase
{
    public function testAServerTimeIsAnotherInstantOnEachServer(): void
    {
        $date = TimelineDate::fromArray(['at' => '2027-01-26 03:59:59', 'offset' => null]);

        $this->assertSame('2027-01-26T03:59:59+01:00', $date->toInstant(new \DateTimeZone('+01:00'))->format(\DateTimeInterface::ATOM));
        $this->assertSame('2027-01-26T03:59:59-05:00', $date->toInstant(new \DateTimeZone('-05:00'))->format(\DateTimeInterface::ATOM));
    }

    public function testATimeWithItsOffsetIsTheSameInstantOnEveryServer(): void
    {
        $date = TimelineDate::fromArray(['at' => '2026-12-16 11:00:00', 'offset' => 8]);

        foreach (['+01:00', '-05:00'] as $server) {
            $this->assertSame('2026-12-16T11:00:00+08:00', $date->toInstant(new \DateTimeZone($server))->format(\DateTimeInterface::ATOM));
        }
        $this->assertSame('2027-01-31T19:59:59+00:00', TimelineDate::fromTimestamp(1801425599)->toInstant(new \DateTimeZone('+01:00'))->format(\DateTimeInterface::ATOM));
    }

    public function testAServerTimeIsPastOnceItIsOnTheLastServer(): void
    {
        $date = TimelineDate::fromArray(['at' => '2027-01-05 18:00:00', 'offset' => null]);

        $this->assertFalse($date->isPast(new \DateTimeImmutable('2027-01-05T17:30:00Z')), 'Over in Europe, not in America');
        $this->assertTrue($date->isPast(new \DateTimeImmutable('2027-01-05T23:00:01Z')));
    }
}
