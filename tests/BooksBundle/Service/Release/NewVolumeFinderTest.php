<?php

namespace App\Tests\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The new and the upcoming volumes of a shelf, on titles and file names as real shelves and RanobeDB write them.
 */
class NewVolumeFinderTest extends TestCase
{
    use ShelfSeriesTestTrait;

    /**
     * @param list<string|array{string, ?int}> $releases titles, released in the past unless a date is given
     * @param list<array{?string, string}> $books title and path
     * @param list<string> $expected titles
     */
    #[DataProvider('shelves')]
    public function testTheVolumesAfterTheLastOneOfTheShelf(array $releases, array $books, array $expected): void
    {
        $this->assertSame($expected, array_column($this->find($releases, $books)->newVolumes, 'title'));
    }

    public static function shelves(): iterable
    {
        yield 'a volume missing in the middle is not new' => [
            ['Loner Life Vol. 7', 'Loner Life Vol. 8', 'Loner Life Vol. 9', 'Loner Life Vol. 10'],
            [['Loner Life Vol. 7', '/L/7.epub'], ['Loner Life Vol. 9', '/L/9.epub']],
            ['Loner Life Vol. 10'],
        ];
        yield 'years, each counting from 1, with half volumes' => [
            ['Classroom of the Elite Vol. 11', 'Classroom of the Elite Vol. 11.5', 'Classroom of the Elite: Year 2 Vol. 1', 'Classroom of the Elite: Year 2 Vol. 4', 'Classroom of the Elite: Year 2 Vol. 4.5', 'Classroom of the Elite: Year 3 Vol. 1'],
            [['Classroom of the Elite Vol. 11.5', '/C/Year 1/LN 11.5.epub'], ['Classroom of the Elite Year 2 Vol. 4', '/C/Year 2/LN 04.epub']],
            ['Classroom of the Elite: Year 2 Vol. 4.5', 'Classroom of the Elite: Year 3 Vol. 1'],
        ];
        yield 'parts, and a title without the subtitle of the series' => [
            ['Bookworm: I’ll Do Anything! Part 4: Founder Volume 9', 'Bookworm: I’ll Do Anything! Part 5: Avatar Volume 1', 'Bookworm: I’ll Do Anything! Part 5: Avatar Volume 2'],
            [['Bookworm: Part 4 Founder Volume 9', '/B/LN 04.9.epub'], ['Bookworm: Part 5 Avatar Volume 1', '/B/LN 05.1.epub'], ['Bookworm: Official Fanbook Volume 3', '/B/Fanbook 03.epub']],
            ['Bookworm: I’ll Do Anything! Part 5: Avatar Volume 2'],
        ];
        yield 'a series that never numbers its titles: the position' => [
            ['Rascal Does Not Dream of Bunny Girl Senpai', 'Rascal Does Not Dream of Petite Devil Kohai', 'Rascal Does Not Dream of Logical Witch'],
            [['Rascal Does Not Dream of Petite Devil Kohai, Vol. 2', '/R/LN 02.epub']],
            ['Rascal Does Not Dream of Logical Witch'],
        ];
        yield 'numbers only in the file names, "Part" being no volume' => [
            ['BAKEMONOGATARI Part 1', 'BAKEMONOGATARI Part 2', 'KIZUMONOGATARI'],
            [['BAKEMONOGATARI, Part 2: Monster Tale', '/M/Monogatari - LN 02 - Bakemonogatari Part 2.epub']],
            ['KIZUMONOGATARI'],
        ];
        yield 'a part named after the volume is of its subtitle' => [
            ['Overlord, Vol. 5: The Men of the Kingdom Part 2', 'Overlord, Vol. 6: The Two Leaders'],
            [['Overlord, Vol. 5: The Men of the Kingdom Part 2', '/O/5.epub']],
            ['Overlord, Vol. 6: The Two Leaders'],
        ];
        yield 'short stories between two volumes' => [
            ['Arifureta: Volume 12', 'Arifureta: Short Stories', 'Arifureta: Volume 13', 'Arifureta: More Stories', 'Arifureta: Volume 14'],
            [['Arifureta Vol. 13', '/A/LN 13.epub']],
            ['Arifureta: More Stories', 'Arifureta: Volume 14'],
        ];
        yield 'a volume 99.9 in the middle of the series' => [
            ['Saga Vol. 11', 'Saga: Stories', 'Saga Vol. 99.9', 'Saga Vol. 12', 'Saga: Stories 2', 'Saga Vol. 13'],
            [['Saga Vol. 11', '/S/11.epub'], ['Saga Vol. 99.9', '/S/99.9.epub'], ['Saga Vol. 12', '/S/12.epub']],
            ['Saga: Stories 2', 'Saga Vol. 13'],
        ];
        yield 'a book that is none of the volumes does not count' => [
            ['Saga Vol. 1', 'Saga Vol. 2', 'Saga Vol. 3'],
            [['Saga Vol. 1', '/S/1.epub'], ['Saga Vol. 2.5', '/S/2.5.epub']],
            ['Saga Vol. 2', 'Saga Vol. 3'],
        ];
        yield 'no book is one of the volumes: by number' => [
            ['Saga Vol. 1', 'Saga Vol. 2', 'Saga: Stories', 'Saga Vol. 3', 'Saga: Stories 2'],
            [['Saga Vol. 1.5', '/S/1.5.epub'], ['Saga Vol. 2.5', '/S/2.5.epub']],
            ['Saga Vol. 3', 'Saga: Stories 2'],
        ];
        yield 'a book of the shelf with the very title of the release' => [
            ['The Angel Next Door, Vol. 1', 'The Angel’s Diary, Volume 2'],
            [['The Angel Next Door, Vol. 1', '/T/1.epub'], ["The Angel's Diary, Volume 2", '/T/Diary.epub']],
            [],
        ];
        yield 'not out yet, today, and a day not known' => [
            ['Saga Vol. 1', ['Saga Vol. 2', 20261226], ['Saga Vol. 3', 20261227], ['Saga Vol. 4', 20261299], ['Saga Vol. 5', 20279999]],
            [['Saga Vol. 1', '/S/1.epub']],
            ['Saga Vol. 2'],
        ];
        yield 'no English release' => [
            ['Saga Vol. 1', ['Saga Vol. 2', null], 'Saga Vol. 3'],
            [['Saga Vol. 1', '/S/1.epub']],
            ['Saga Vol. 3'],
        ];
        yield 'nothing to start from' => [
            ['86--EIGHTY-SIX, Vol. 1'],
            [['86—EIGHTY-SIX', '/8/86.epub'], [null, '/8/Fan book.epub']],
            [],
        ];
        yield 'an empty shelf' => [['Saga Vol. 1'], [], []];
        yield 'a shelf without a series' => [[], [['Saga Vol. 1', '/S/1.epub']], []];
    }

    /**
     * @param list<string|array{string, ?int}> $releases
     * @param list<string> $books titles
     * @param list<string> $expected titles
     */
    #[DataProvider('gaps')]
    public function testTheVolumesBetweenTheFirstAndTheLastOneOfTheShelf(array $releases, array $books, array $expected): void
    {
        $series = $this->find($releases, array_map(static fn (string $title): array => [$title, '/S/a.epub'], $books));

        $this->assertSame($expected, array_column($series->skippedVolumes, 'title'));
        $this->assertSame([], array_intersect($expected, array_column($series->newVolumes, 'title')));
    }

    public static function gaps(): iterable
    {
        $volumes = ['Saga Vol. 1', 'Saga Vol. 2', 'Saga: Stories', 'Saga Vol. 3', 'Saga Vol. 4', 'Saga Vol. 5'];

        yield 'not the ones before the first, nor after the last' => [$volumes, ['Saga Vol. 2', 'Saga Vol. 4'], ['Saga: Stories', 'Saga Vol. 3']];
        yield 'nothing between them' => [$volumes, ['Saga Vol. 3', 'Saga Vol. 4'], []];
        yield 'one volume' => [$volumes, ['Saga Vol. 3'], []];
        yield 'only the ones that are out in English' => [
            ['Saga Vol. 1', ['Saga Vol. 2', null], ['Saga Vol. 3', 20270101], 'Saga Vol. 4', 'Saga Vol. 5'],
            ['Saga Vol. 1', 'Saga Vol. 5'],
            ['Saga Vol. 4'],
        ];
        yield 'a book that is none of the volumes can be any of them' => [$volumes, ['Saga Vol. 1', 'Saga Vol. 2.5', 'Saga Vol. 5'], []];
        yield 'of two books of one volume, one can be another volume' => [$volumes, ['Saga Vol. 1', 'Saga Vol. 1: The Sea', 'Saga Vol. 5'], []];
        yield 'no book is one of the volumes' => [$volumes, ['Saga Vol. 1.5', 'Saga Vol. 4.5'], []];
    }

    public function testTheDatesAsFarAsTheyAreKnown(): void
    {
        $series = $this->find(['Saga Vol. 1', ['Saga Vol. 2', 20240509], ['Saga Vol. 3', 20250699], ['Saga Vol. 4', 20259999]], [['Saga Vol. 1', '/S/1.epub']]);

        $this->assertSame(['2024-05-09', '2025-06', '2025'], array_column($series->newVolumes, 'date'));
        $this->assertSame([], $series->upcomingVolumes);
    }

    public function testTheUpcomingVolumesByDate(): void
    {
        $series = $this->find([
            // Already on the shelf, which has another edition of it
            ['Saga Vol. 1', 20270101],
            ['Saga Vol. 2', 20261226],
            ['Saga Vol. 3', 99999999],
            ['Saga Vol. 4', 20279999],
            ['Saga Vol. 5', 20270399],
            ['Saga Vol. 6', 20270331],
            ['Saga Vol. 7', 20270401],
        ], [['Saga Vol. 1', '/S/1.epub']]);

        $this->assertSame(['Saga Vol. 2'], array_column($series->newVolumes, 'title'));
        $this->assertSame([
            ['title' => 'Saga Vol. 6', 'date' => '2027-03-31'],
            ['title' => 'Saga Vol. 5', 'date' => '2027-03'],
            ['title' => 'Saga Vol. 7', 'date' => '2027-04-01'],
            ['title' => 'Saga Vol. 4', 'date' => '2027'],
            ['title' => 'Saga Vol. 3', 'date' => ''],
        ], $series->upcomingVolumes);
    }

    /**
     * The series with the volume that each book is, as the sorter tells the finder.
     *
     * @param list<string|array{string, ?int}> $releases
     * @param list<array{?string, string}> $books
     */
    private function find(array $releases, array $books): SortedSeries
    {
        $shelf = new Shelf()->setPath('');
        self::addSeries($shelf, 677, 'Saga', array_column(array_map(static fn (string|array $release): array => [...(array) $release, 20200101], $releases), 1, 0));
        foreach ($books as [, $url]) {
            // Whatever the titles say, the books are of this series
            $shelf->findOrNewPart(explode('/', $url)[1])->setRanobedbId(677);
        }

        return new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-26 12:00')))->sort($shelf, array_map(static fn (int $id, array $book): array => ['id' => $id, 'title' => $book[0], 'url' => $book[1]], array_keys($books), $books))[0];
    }
}
