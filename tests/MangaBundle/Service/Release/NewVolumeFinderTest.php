<?php

namespace App\Tests\MangaBundle\Service\Release;

use App\MangaBundle\Service\Release\NewVolumeFinder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

class NewVolumeFinderTest extends TestCase
{
    private const array RELEASES = [
        ['number' => 1.0, 'date' => '2024-01-01'],
        ['number' => 2.0, 'date' => '2025-01-01'],
        ['number' => 3.0, 'date' => '2026-12-26'],
        ['number' => 3.5, 'date' => '2027-06-01'],
        ['number' => 4.0, 'date' => '2026-12-27'],
    ];

    public function testTheVolumesAfterTheLastOneOfTheLibrary(): void
    {
        $this->assertSame([
            'new' => [['title' => 'Volume 2', 'date' => '2025-01-01'], ['title' => 'Volume 3', 'date' => '2026-12-26']],
            'upcoming' => [['title' => 'Volume 4', 'date' => '2026-12-27'], ['title' => 'Volume 3.5', 'date' => '2027-06-01']],
        ], $this->finder()->find(self::RELEASES, 1.0), 'New from its day on; the ones to come by date');
        $this->assertSame([], $this->finder()->find(self::RELEASES, 3.0)['new'], 'A volume missing in the middle is not new');
    }

    public function testNothingToCompare(): void
    {
        $nothing = ['new' => [], 'upcoming' => []];

        $this->assertSame($nothing, $this->finder()->find(self::RELEASES, null), 'Only chapters');
        $this->assertSame($nothing, $this->finder()->find(null, 1.0), 'Never looked for');
    }

    private function finder(): NewVolumeFinder
    {
        return new NewVolumeFinder(new MockClock('2026-12-26 23:00'));
    }
}
