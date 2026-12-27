<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\NextBookFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The next volume the reader offers at the end of a book (NextBookFinder), on titles and file names of real shelves:
 * - by the number in the titles, else in the file names, else in the metadata of the series; half volumes, gaps and two
 *   editions of the same volume;
 * - by the number in the file names among the ones that differ only by it, whatever their titles count;
 * - never a volume of another series of the same folder;
 * - a book without a number follows the last volume when its file name does, and no volume follows it that way;
 * - never out of the first folder below the shelf, or of the first-level folder for a book in no shelf.
 */
class NextBookFinderTest extends TestCase
{
    /**
     * @param array<string, array{?string, ?string}> $books title and series index by path
     */
    private function next(array $books, string $of, ?string $shelfPath): ?string
    {
        $shelf = $shelfPath === null ? null : (new Shelf())->setName('Shelf')->setPath($shelfPath);
        $entities = [];
        foreach ($books as $url => [$title, $index]) {
            $entities[$url] = (new Book())
                ->setUrl($url)
                ->setLibrary((new Library())->setName('Novels'))
                ->setShelf($shelf)
                ->setBookMetadata((new BookMetadata())->setTitle($title)->setSeriesIndex($index));
        }
        $repository = $this->createStub(BookRepository::class);
        $repository->method($shelf === null ? 'findNotInShelves' : 'findByShelf')->willReturn(array_values($entities));

        return (new NextBookFinder($repository, new BookFolderGrouper()))->find($entities[$of])?->getUrl();
    }

    /**
     * @return iterable<string, array{array<string, array{?string, ?string}>, string, ?string}>
     */
    public static function shelves(): iterable
    {
        $numbered = [
            '/S/Saga 1.epub' => ['Saga, Vol. 1', null],
            '/S/Saga 10.epub' => ['Saga, Vol. 10', null],
            '/S/Saga 2.epub' => ['Saga, Vol. 2', null],
            '/S/Saga 2.5.epub' => ['Saga, Vol. 2.5', null],
        ];
        yield 'the number of the title' => [$numbered, '/S/Saga 1.epub', '/S/Saga 2.epub'];
        yield 'a half volume' => [$numbered, '/S/Saga 2.epub', '/S/Saga 2.5.epub'];
        yield 'a gap' => [$numbered, '/S/Saga 2.5.epub', '/S/Saga 10.epub'];
        yield 'the last volume' => [$numbered, '/S/Saga 10.epub', null];

        yield 'the title wins over the file name' => [[
            '/S/a.epub' => ['Saga: Year 2 Vol. 1', null],
            '/S/b - LN 12.epub' => ['Saga, Vol. 12', null],
        ], '/S/b - LN 12.epub', '/S/a.epub'];

        $files = [
            '/S/Monogatari - LN 01.epub' => ['BAKEMONOGATARI', null],
            '/S/Monogatari - LN 02.epub' => [null, null],
            '/S/Monogatari - LN 03.epub' => ['KIZUMONOGATARI', null],
        ];
        yield 'the number of the file name' => [$files, '/S/Monogatari - LN 01.epub', '/S/Monogatari - LN 02.epub'];
        yield 'no title' => [$files, '/S/Monogatari - LN 02.epub', '/S/Monogatari - LN 03.epub'];

        yield 'the number of the metadata' => [[
            '/S/Saga XII.epub' => ['Saga XII', '12.00'],
            '/S/Saga XIII.epub' => ['Saga XIII', '13.00'],
            '/S/Saga Vol. 11.epub' => ['Saga, Vol. 11', null],
        ], '/S/Saga Vol. 11.epub', '/S/Saga XII.epub'];

        $editions = [
            '/S/Saga 1.epub' => ['Saga, Vol. 1', null],
            '/S/Saga 2 (new).epub' => ['Saga, Vol. 2', null],
            '/S/Saga 2.epub' => ['Saga, Vol. 2', null],
        ];
        yield 'two editions of the next volume: one of them' => [$editions, '/S/Saga 1.epub', '/S/Saga 2 (new).epub'];
        yield 'another edition of the last volume is not the next one' => [$editions, '/S/Saga 2 (new).epub', null];

        $extras = [
            '/S/Saga - LN 01.epub' => ['Saga, Vol. 1', null],
            '/S/Saga - LN 02.epub' => ['Saga, Vol. 2', null],
            '/S/Saga - LN EX.epub' => ['Saga EX', null],
            '/S/Saga - Prologue.epub' => ['Saga: Prologue', null],
        ];
        yield 'a book without number after the last volume' => [$extras, '/S/Saga - LN 02.epub', '/S/Saga - LN EX.epub'];
        yield 'and the one after it, by file name' => [$extras, '/S/Saga - LN EX.epub', '/S/Saga - Prologue.epub'];
        yield 'the last one by file name' => [$extras, '/S/Saga - Prologue.epub', null];
        yield 'file names in natural order' => [[
            '/S/Tale 10.epub' => ['Tale of the sea', null],
            '/S/Tale 2.epub' => ['Tale of the wind', null],
            '/S/Tale 1.epub' => ['Tale of the fire', null],
        ], '/S/Tale 1.epub', '/S/Tale 2.epub'];

        $counted = [
            '/S/Monogatari - LN 03 - Bakemonogatari Part 3.epub' => ['BAKEMONOGATARI, Part 3: Monster Tale', null],
            '/S/Monogatari - LN 04 - Kizumonogatari.epub' => ['Monogatari - Volume 03 - Kizumonogatari', null],
            '/S/Monogatari - LN 05 - Nisemonogatari Part 1.epub' => ['NISEMONOGATARI Part 1', null],
            '/S/Monogatari - LN 06 - Nisemonogatari Part 2.epub' => ['NISEMONOGATARI 2', null],
            '/S/Monogatari - LN 07 - Nekomonogatari Black.epub' => ['Monogatari Series vol.06 - Nekomonogatari (Black)/Tsubasa Family', null],
        ];
        $names = array_keys($counted);
        foreach ($names as $position => $name) {
            yield 'titles that count in another way: ' . $name => [$counted, $name, $names[$position + 1] ?? null];
        }

        yield 'a title that counts too much' => [[
            '/S/Saga - LN 01.epub' => ['Saga, Vol. 1', null],
            '/S/Saga - LN 02.epub' => ['Saga, Vol. 5', null],
            '/S/Saga - LN 03.epub' => ['Saga, Vol. 3', null],
        ], '/S/Saga - LN 01.epub', '/S/Saga - LN 02.epub'];

        $two = [
            '/S/Konosuba - An Explosion - LN 01.epub' => ['Konosuba: An Explosion, Vol. 1', null],
            '/S/Konosuba - An Explosion - LN 02.epub' => ['Konosuba: An Explosion, Vol. 2', null],
            '/S/Konosuba - An Explosion - LN 03.epub' => ['Konosuba: An Explosion, Vol. 3', null],
            '/S/Konosuba - An Explosion Bonus Story - LN 01.epub' => ['Konosuba: An Explosion Bonus Story, Vol. 1', null],
            '/S/Konosuba - An Explosion Bonus Story - LN 02.epub' => ['Konosuba: An Explosion Bonus Story, Vol. 2', null],
        ];
        yield 'two series: the first' => [$two, '/S/Konosuba - An Explosion - LN 01.epub', '/S/Konosuba - An Explosion - LN 02.epub'];
        yield 'two series: the last volume of the first' => [$two, '/S/Konosuba - An Explosion - LN 03.epub', null];
        yield 'two series: the second' => [$two, '/S/Konosuba - An Explosion Bonus Story - LN 01.epub', '/S/Konosuba - An Explosion Bonus Story - LN 02.epub'];
        yield 'two series: the last volume of the second' => [$two, '/S/Konosuba - An Explosion Bonus Story - LN 02.epub', null];

        $mixed = [
            '/S/Shinmai - Volume 03.epub' => ['Shinmai - Volume 03', null],
            '/S/Shinmai_Volume 4.epub' => ['Shinmai:Volume 4', null],
            '/S/Shinmai vol.07.epub' => ['Shinmai vol.07', null],
            '/S/Shinmai - Volume 08.epub' => ['Shinmai - Volume 08', null],
            '/S/Shinmai no Testament_ Volume 09.epub' => ['Shinmai no Testament: Volume 09', null],
            '/S/Shinmai - Volume 11.epub' => ['Shinmai - Volume 11', null],
        ];
        $names = array_keys($mixed);
        foreach ($names as $position => $name) {
            yield 'one series with names of many kinds: ' . $name => [$mixed, $name, $names[$position + 1] ?? null];
        }

        yield 'the parts of the titles in file names that start again' => [[
            '/S/Saga - LN 01 (Year 1).epub' => ['Saga: Year 1 Vol. 1', null],
            '/S/Saga - LN 01 (Year 2).epub' => ['Saga: Year 2 Vol. 1', null],
            '/S/Saga - LN 02 (Year 1).epub' => ['Saga: Year 1 Vol. 2', null],
        ], '/S/Saga - LN 02 (Year 1).epub', '/S/Saga - LN 01 (Year 2).epub'];

        $folders = [
            '/S/Saga 1.epub' => ['Saga, Vol. 1', null],
            '/S/Part 2/Saga 2.epub' => ['Saga, Vol. 2', null],
            '/S/Part 2/Extra/Saga 3.epub' => ['Saga, Vol. 3', null],
            '/S/Side Story/Side 3.epub' => ['Side Story, Vol. 3', null],
        ];
        yield 'not a book of a sub-folder' => [$folders, '/S/Saga 1.epub', null];
        yield 'the folders below the first one count as it' => [$folders, '/S/Part 2/Saga 2.epub', '/S/Part 2/Extra/Saga 3.epub'];
        yield 'not a book of another sub-folder' => [$folders, '/S/Part 2/Extra/Saga 3.epub', null];
    }

    /**
     * @param array<string, array{?string, ?string}> $books
     */
    #[DataProvider('shelves')]
    public function testTheNextBookOfAShelf(array $books, string $of, ?string $expected): void
    {
        $this->assertSame($expected, $this->next($books, $of, '/S'));
    }

    public function testABookInNoShelfIsFollowedByTheOnesOfItsFolder(): void
    {
        $books = [
            '/Saga/Saga 1.epub' => ['Saga, Vol. 1', null],
            '/Saga/Saga 3.epub' => ['Saga, Vol. 3', null],
            '/Tale/Tale 2.epub' => ['Tale, Vol. 2', null],
            '/Alone 1.epub' => ['Alone, Vol. 1', null],
            '/Other 2.epub' => ['Other, Vol. 2', null],
        ];

        $this->assertSame('/Saga/Saga 3.epub', $this->next($books, '/Saga/Saga 1.epub', null));
        $this->assertNull($this->next($books, '/Saga/Saga 3.epub', null));
        $this->assertNull($this->next($books, '/Alone 1.epub', null), 'The books at the root of the library are not a series');
    }
}
