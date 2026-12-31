<?php

namespace App\Tests\MangaBundle\Service\Release;

use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\Release\NewVolumeFinder;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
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
            'skipped' => [],
            'upcoming' => [['title' => 'Volume 4', 'date' => '2026-12-27'], ['title' => 'Volume 3.5', 'date' => '2027-06-01']],
        ], $this->find(self::RELEASES, [self::volume(1)]), 'New from its day on; the ones to come by date');
        $this->assertSame([], $this->find(self::RELEASES, [self::volume(3)])['new']);
        $this->assertCount(2, $this->find(self::RELEASES, [self::volume(1), self::volume(2, DiskState::Missing), self::volume(3, DiskState::Ignored)])['new'], 'Only the ones on the disk count');
    }

    public function testNothingToCompare(): void
    {
        $nothing = ['new' => [], 'skipped' => [], 'upcoming' => []];

        $this->assertSame($nothing, $this->find(self::RELEASES, []), 'Only chapters');
        $this->assertSame($nothing, $this->find(self::RELEASES, [self::volume(null)]), 'Without a number');
        $this->assertSame($nothing, $this->find(self::RELEASES, [self::volume(1, DiskState::Missing), self::volume(3, DiskState::Missing)]), 'All gone');
        $this->assertSame($nothing, $this->find(null, [self::volume(1)]), 'Never looked for');
    }

    /**
     * @param list<array{number: ?float, state: DiskState, path: string, type: PartType}> $volumes
     * @param list<string>                                                $expected
     */
    #[DataProvider('gaps')]
    public function testTheVolumesBetweenTheFirstAndTheLastOneOfTheLibrary(array $volumes, array $expected, bool $hasChapters = false): void
    {
        $releases = array_map(static fn (int $number): array => ['number' => (float) $number, 'date' => sprintf('2020-0%d-01', $number)], range(1, 6));

        $this->assertSame($expected, array_column($this->find($releases, $volumes, $hasChapters)['skipped'], 'title'));
    }

    public static function gaps(): iterable
    {
        yield 'not the ones before the first, nor after the last' => [[self::volume(5), self::volume(2)], ['Volume 3', 'Volume 4']];
        yield 'no gap' => [[self::volume(2), self::volume(3)], []];
        yield 'one whose file is gone' => [[self::volume(1), self::volume(2, DiskState::Missing), self::volume(4)], ['Volume 3']];
        yield 'one that is ignored' => [[self::volume(1), self::volume(2, DiskState::Ignored), self::volume(4)], ['Volume 3']];
        yield 'after the last one on the disk they are new' => [[self::volume(1), self::volume(3), self::volume(6, DiskState::Missing)], ['Volume 2']];
        yield 'one of the chapters can be of the volume' => [[self::volume(1), self::volume(4)], [], true];
        yield 'a volume without a number can be any' => [[self::volume(1), self::volume(null), self::volume(4)], []];
        yield 'a file with several volumes' => [[self::volume(1, path: 'v01-03.cbz'), self::volume(4)], []];
        // The scan reads these names in the same way: there is no extension to take off, and the folder above counts
        yield 'a folder with several volumes' => [[self::volume(1, path: 'Saga Vol. 1-3', type: PartType::Folder), self::volume(4)], []];
        yield 'the pages of several volumes in a folder of their own' => [[self::volume(1, path: 'Saga v01-03/images', type: PartType::Folder), self::volume(4)], []];
        yield 'a number in the name of the series' => [[self::volume(1, path: '7-9 Saga 1.cbz'), self::volume(3, path: '7-9 Saga 3.cbz')], ['Volume 2']];
    }

    public function testASkippedVolumeCameOut(): void
    {
        $volumes = [self::volume(1), self::volume(5)];

        $this->assertSame(
            [['title' => 'Volume 2', 'date' => '2025-01-01'], ['title' => 'Volume 3', 'date' => '2026-12-26']],
            $this->find(self::RELEASES, $volumes)['skipped'],
            'The fourth one is still to come',
        );
        $this->assertSame([], $this->find([['number' => 1.0, 'date' => '2024-01-01']], $volumes)['skipped'], 'MangaBaka does not know the others');
    }

    public function testWithoutReleasesTheNumbersSayWhatWasSkipped(): void
    {
        $expected = [['title' => 'Volume 2', 'date' => null], ['title' => 'Volume 3', 'date' => null]];

        foreach ([null, []] as $releases) {
            $this->assertSame($expected, $this->find($releases, [self::volume(1), self::volume(1.5), self::volume(4)])['skipped']);
        }
        $this->assertSame([], $this->find(null, [self::volume(1), self::volume(20200131)])['skipped'], 'A date is no volume');
    }

    /**
     * @return array{number: ?float, state: DiskState, path: string, type: PartType} as SeriesRepository::volumes() gives it
     */
    private static function volume(?float $number, DiskState $state = DiskState::Present, ?string $path = null, PartType $type = PartType::Archive): array
    {
        return ['number' => $number, 'state' => $state, 'path' => $path ?? "Volume $number.cbz", 'type' => $type];
    }

    /**
     * @param list<array{number: float, date: string}>|null $releases
     * @param list<array{number: ?float, state: DiskState, path: string, type: PartType}> $volumes
     *
     * @return array{new: list<array{title: string, date: ?string}>, skipped: list<array{title: string, date: ?string}>, upcoming: list<array{title: string, date: ?string}>}
     */
    private function find(?array $releases, array $volumes, bool $hasChapters = false): array
    {
        $series = new Series(MangaFixture::library(), '7-9 Saga');
        if ($releases !== null) {
            $series->setReleases(1, $releases, new \DateTimeImmutable('2026-12-26'));
        }

        return new NewVolumeFinder(new MockClock('2026-12-26 23:00'))->find($series, $volumes, $hasChapters);
    }
}
