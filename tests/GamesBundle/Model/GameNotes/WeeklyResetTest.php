<?php

namespace App\Tests\GamesBundle\Model\GameNotes;

use App\GamesBundle\Model\GameNotes\GameNotes;
use App\GamesBundle\Model\GameNotes\GameNotesFetchedAtTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WeeklyResetTest extends TestCase
{
    private static function notes(?string $fetchedAt): GameNotes
    {
        $notes = new class implements GameNotes {
            use GameNotesFetchedAtTrait;
        };

        return $notes->setFetchedAt($fetchedAt !== null ? new \DateTimeImmutable($fetchedAt) : null);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function resets(): iterable
    {
        yield 'sunday' => ['2026-12-27T20:00:00+01:00', '+01:00', '2026-12-28T04:00:00+01:00'];
        yield 'monday before the reset' => ['2026-12-28T03:59:59+01:00', '+01:00', '2026-12-28T04:00:00+01:00'];
        yield 'at the reset' => ['2026-12-28T04:00:00+01:00', '+01:00', '2027-01-04T04:00:00+01:00'];
        yield 'middle of the week' => ['2026-12-30T12:00:00+01:00', '+01:00', '2027-01-04T04:00:00+01:00'];
        // Monday in Europe, still Sunday on the server
        yield 'server behind' => ['2026-12-28T05:00:00+01:00', '-05:00', '2026-12-28T04:00:00-05:00'];
        // Sunday in Europe, already past the reset on the server
        yield 'server ahead' => ['2026-12-27T22:00:00+01:00', '+08:00', '2027-01-04T04:00:00+08:00'];
    }

    #[DataProvider('resets')]
    public function testTheResetIsTheFirstMondayAtFourOfTheServerAfterTheFetch(string $fetchedAt, string $timezone, string $expected): void
    {
        $this->assertEquals(new \DateTimeImmutable($expected), self::notes($fetchedAt)->weeklyResetAfterFetch(new \DateTimeZone($timezone)));
    }

    public function testTheResetIsUnknownWithoutAFetchTime(): void
    {
        $this->assertNull(self::notes(null)->weeklyResetAfterFetch(new \DateTimeZone('UTC')));
    }
}
