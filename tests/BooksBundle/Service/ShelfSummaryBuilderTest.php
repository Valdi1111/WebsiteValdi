<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Model\ShelfSummary;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\BooksBundle\Service\ShelfSummaryBuilder;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The shelves index (ShelfSummaryBuilder) from the rows of BookRepository::shelfStatistics():
 * - per shelf and for the books in no shelf: the books, the finished ones (fraction 1), the started ones (between
 *   0 and 1), the sub-folders holding books, the last reading (only a progress beyond the start counts), the last
 *   book added, the thumbnail of the first book that has a cover with its cover version, never the one of another book
 *   while it is not made, and before it the cover that an admin chose;
 * - the shelves in the order given, a shelf without books with zeros and no dates, a shelf id as the string the
 *   database may give;
 * - a shelf whose folder is missing, and how many books of each one have no file;
 * - the volumes to come of all the shelves together, by date;
 * - BookCoverUrlGenerator: the version appended with "?" or "&", encoded, no version for a cover without one, and no
 *   address for an image that is not made.
 */
class ShelfSummaryBuilderTest extends TestCase
{
    use ShelfSeriesTestTrait;

    /** @var list<array{string, string}> path and filter of each thumbnail URL asked for */
    private array $thumbnails = [];

    /** @var list<string> the books without their images */
    private array $waiting = [];

    private function builder(string $query = ''): ShelfSummaryBuilder
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(fn (string $path): bool => !in_array($path, $this->waiting, true));
        $cacheManager->method('getBrowserPath')->willReturnCallback(function (string $path, string $filter) use ($query): string {
            $this->thumbnails[] = [$path, $filter];

            return "https://books.test/media/cache/resolve/$filter/$path$query";
        });

        return new ShelfSummaryBuilder(new BookCoverUrlGenerator($cacheManager), new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-26'))));
    }

    private function shelf(int $id, string $name, string $path): Shelf
    {
        $shelf = (new Shelf())->setName($name)->setPath($path);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, $id);

        return $shelf;
    }

    /**
     * @return array{shelfId: int|string|null, id: int, url: string, created: \DateTimeImmutable, title: ?string, cover: ?bool, coverVersion: ?string, missing: bool, fraction: ?float, lastRead: ?\DateTimeImmutable}
     */
    private static function row(int|string|null $shelfId, int $id, string $url, string $created, ?bool $cover = false, ?string $coverVersion = null, ?float $fraction = null, ?string $lastRead = null, bool $missing = false): array
    {
        return [
            'shelfId' => $shelfId,
            'id' => $id,
            'url' => $url,
            'created' => new \DateTimeImmutable($created),
            'title' => null,
            'cover' => $cover,
            'coverVersion' => $coverVersion,
            'missing' => $missing,
            'fraction' => $fraction,
            'lastRead' => $lastRead === null ? null : new \DateTimeImmutable($lastRead),
        ];
    }

    public function testTheSummaryOfEveryShelfAndOfTheBooksInNoShelf(): void
    {
        $overlord = $this->shelf(5, 'Overlord', '/Overlord');
        $saga = $this->shelf(7, 'Saga', '/Saga');
        $alpha = $this->shelf(3, 'Alpha', '/Alpha');
        $rows = [
            self::row(3, 21, '/Alpha/Book.epub', '2026-02-02', true, '0000beef', 1.0, '2026-02-03'),
            // An id as a string, as a scalar result may give it; outside the shelf folder (moved): no sub-folder
            self::row('5', 10, '/Elsewhere/Moved.epub', '2026-01-10'),
            // Never opened, no cover
            self::row(5, 11, '/Overlord/Overlord 01.epub', '2026-01-01', false, null, null, null),
            // The first book with a cover, finished
            self::row(5, 12, '/Overlord/Part 1/Vol 1.epub', '2026-03-01', true, 'abc', 1.0, '2026-05-01'),
            // Another cover, started: the most recent real reading
            self::row(5, 13, '/Overlord/Part 1/Vol 2.epub', '2026-02-01', true, 'def', 0.5, '2026-06-01'),
            // The progress "Add book" creates (fraction 0) is the newest one, and must not count as a reading
            self::row(5, 14, '/Overlord/Part 2/Vol 1.epub', '2026-01-15', null, null, 0.0, '2026-12-01'),
            // Deeper: counted in the sub-folder "Part 2"
            self::row(5, 15, '/Overlord/Part 2/Side/Vol 2.epub', '2026-01-20', false, null, 0.99, '2026-04-01'),
            self::row(null, 31, '/Alone.epub', '2026-07-01'),
            self::row(null, 32, '/Loose/Book.epub', '2026-06-15', true, 'v 1/2', 0.2, '2026-08-01'),
            self::row(null, 33, '/Loose/Deeper/Book.epub', '2026-09-01', true, 'later', 1.0, '2026-07-01'),
            self::row(null, 34, '/Other/Book.epub', '2026-05-05'),
        ];

        $result = $this->builder()->build([$overlord, $saga, $alpha], $rows);

        $this->assertSame(['shelves', 'not_in_shelves', 'upcoming_volumes'], array_keys($result));
        $this->assertSame([], $result['upcoming_volumes'], 'No shelf has a series');
        $this->assertEquals([
            new ShelfSummary(
                id: 5,
                name: 'Overlord',
                path: '/Overlord',
                booksCount: 6,
                readCount: 1,
                readingCount: 2,
                foldersCount: 2,
                lastRead: new \DateTimeImmutable('2026-06-01'),
                lastAdded: new \DateTimeImmutable('2026-03-01'),
                coverBookId: 12,
                coverUrl: 'https://books.test/media/cache/resolve/books_thumb/12?v=abc',
            ),
            new ShelfSummary(id: 7, name: 'Saga', path: '/Saga'),
            new ShelfSummary(
                id: 3,
                name: 'Alpha',
                path: '/Alpha',
                booksCount: 1,
                readCount: 1,
                readingCount: 0,
                foldersCount: 0,
                lastRead: new \DateTimeImmutable('2026-02-03'),
                lastAdded: new \DateTimeImmutable('2026-02-02'),
                coverBookId: 21,
                coverUrl: 'https://books.test/media/cache/resolve/books_thumb/21?v=0000beef',
            ),
        ], $result['shelves'], 'The shelves in the order given');

        $this->assertEquals(new ShelfSummary(
            id: null,
            name: null,
            path: null,
            booksCount: 4,
            readCount: 1,
            readingCount: 1,
            // "Loose" and "Other" below the library root; "/Alone.epub" is in no folder
            foldersCount: 2,
            lastRead: new \DateTimeImmutable('2026-08-01'),
            lastAdded: new \DateTimeImmutable('2026-09-01'),
            coverBookId: 32,
            coverUrl: 'https://books.test/media/cache/resolve/books_thumb/32?v=v%201%2F2',
        ), $result['not_in_shelves']);

        $this->assertSame([['12', 'books_thumb'], ['21', 'books_thumb'], ['32', 'books_thumb']], $this->thumbnails, 'One thumbnail per summary, of the first book with a cover, in the order of the summaries');
    }

    public function testACoverThatWaitsIsNotTheOneOfAnotherVolume(): void
    {
        $this->waiting = ['12'];

        [$summary] = $this->builder()->build([$this->shelf(5, 'Overlord', '/Overlord')], [
            self::row(5, 11, '/Overlord/Vol 0.epub', '2026-01-01'),
            self::row(5, 12, '/Overlord/Vol 1.epub', '2026-01-01', true, 'abc'),
            self::row(5, 13, '/Overlord/Vol 2.epub', '2026-01-01', true, 'def'),
        ])['shelves'];

        $this->assertSame([12, null], [$summary->coverBookId, $summary->coverUrl]);
    }

    public function testTheCoverOfTheMainSeries(): void
    {
        $shelf = $this->shelf(5, 'Saga', '/Saga');
        self::addSeries($shelf, 1, 'Saga', ['Saga, Vol. 1' => 20200101]);

        [$summary] = $this->builder()->build([$shelf], [
            self::row(5, 11, '/Saga/Fanbook.epub', '2026-01-01', true, 'abc'),
            self::row(5, 12, '/Saga/Part 1/Saga - Vol 1.epub', '2026-01-01', true, 'def'),
        ])['shelves'];

        $this->assertSame([12, 'https://books.test/media/cache/resolve/books_thumb/12?v=def'], [$summary->coverBookId, $summary->coverUrl], 'As on the page of the shelf (ShelfViewTest)');
    }

    public function testAShelfWithoutBooks(): void
    {
        $result = $this->builder()->build([$this->shelf(7, 'Saga', '/Saga')], []);

        $summary = $result['shelves'][0];
        $this->assertSame(7, $summary->id);
        $this->assertSame('Saga', $summary->name);
        $this->assertSame('/Saga', $summary->path);
        $this->assertSame(0, $summary->booksCount);
        $this->assertSame(0, $summary->readCount);
        $this->assertSame(0, $summary->readingCount);
        $this->assertSame(0, $summary->foldersCount);
        $this->assertNull($summary->lastRead);
        $this->assertNull($summary->lastAdded);
        $this->assertNull($summary->coverUrl);
        $this->assertEquals(new ShelfSummary(null, null, null), $result['not_in_shelves']);
        $this->assertSame([], $this->thumbnails);
    }

    public function testTheNewAndTheSkippedVolumesOfAShelf(): void
    {
        $overlord = $this->shelf(5, 'Overlord', '/Overlord');
        self::addSeries($overlord, 2405, 'Overlord', ['Overlord, Vol. 1' => 20160524, 'Overlord, Vol. 2' => 20160927, 'Overlord, Vol. 3' => 20170131]);
        self::addSeries($overlord, 2406, 'Fanbook', ['Fanbook, Vol. 1' => 20160524, 'Fanbook, Vol. 2' => 20160927, 'Fanbook, Vol. 3' => 20170131], 'side story');
        $saga = $this->shelf(7, 'Saga', '/Saga');

        $result = $this->builder()->build([$overlord, $saga], [
            self::row(5, 1, '/Overlord/Overlord - LN 01.epub', '2026-01-01'),
            self::row(5, 5, '/Overlord/Side/Fanbook - Vol. 1.epub', '2026-01-01'),
            self::row(5, 6, '/Overlord/Side/Fanbook - Vol. 3.epub', '2026-01-01'),
            self::row(7, 2, '/Saga/Saga - LN 01.epub', '2026-01-01'),
            self::row(null, 3, '/Overlord - LN 02.epub', '2026-01-01'),
        ]);

        $this->assertSame([['title' => 'Overlord, Vol. 2', 'date' => '2016-09-27'], ['title' => 'Overlord, Vol. 3', 'date' => '2017-01-31']], $result['shelves'][0]->newVolumes, 'A book in no shelf does not count for it');
        $this->assertSame([['title' => 'Fanbook, Vol. 2', 'date' => '2016-09-27']], $result['shelves'][0]->skippedVolumes, 'Of every series');
        foreach ([$result['shelves'][1], $result['not_in_shelves']] as $summary) {
            $this->assertSame([[], []], [$summary->newVolumes, $summary->skippedVolumes], 'Without a series');
        }
    }

    public function testTheUpcomingVolumesOfEveryShelfByDate(): void
    {
        $overlord = $this->shelf(5, 'Overlord', '/Overlord');
        self::addSeries($overlord, 2405, 'Overlord', ['Overlord, Vol. 2' => 20270199, 'Overlord, Vol. 3' => 20270601]);
        $saga = $this->shelf(7, 'Saga', '/Saga');
        self::addSeries($saga, 1, 'Saga', ['Saga, Vol. 2' => 20270131]);

        $result = $this->builder()->build([$overlord, $saga], [
            self::row(5, 1, '/Overlord/Overlord - LN 01.epub', '2026-01-01'),
            self::row(7, 2, '/Saga/Saga - LN 01.epub', '2026-01-01'),
        ]);

        $this->assertSame([
            ['title' => 'Saga, Vol. 2', 'date' => '2027-01-31', 'shelf' => ['id' => 7, 'name' => 'Saga']],
            ['title' => 'Overlord, Vol. 2', 'date' => '2027-01', 'shelf' => ['id' => 5, 'name' => 'Overlord']],
            ['title' => 'Overlord, Vol. 3', 'date' => '2027-06-01', 'shelf' => ['id' => 5, 'name' => 'Overlord']],
        ], $result['upcoming_volumes']);
        $this->assertSame([], $result['shelves'][0]->newVolumes);
    }

    public function testWhatIsMissingOnTheDisk(): void
    {
        $rows = [
            self::row(5, 11, '/Gone/Vol 1.epub', '2026-01-01', fraction: 1.0, missing: true),
            self::row(5, 12, '/Gone/Vol 2.epub', '2026-01-01', missing: true),
            self::row(7, 21, '/Saga/Vol 1.epub', '2026-01-01'),
            self::row(7, 22, '/Saga/Vol 2.epub', '2026-01-01', missing: true),
            self::row(null, 31, '/Alone.epub', '2026-01-01', missing: true),
        ];

        $result = $this->builder()->build([$this->shelf(5, 'Gone', '/Gone')->setMissing(true), $this->shelf(7, 'Saga', '/Saga')], $rows);

        $state = static fn (ShelfSummary $shelf): array => [$shelf->missing, $shelf->missingCount, $shelf->booksCount, $shelf->readCount];
        $this->assertSame([[true, 2, 2, 1], [false, 1, 2, 0]], array_map($state, $result['shelves']), 'They count as before');
        $this->assertSame([false, 1, 1, 0], $state($result['not_in_shelves']));
    }

    public function testBooksWithoutAnyCoverHaveNoCover(): void
    {
        $result = $this->builder()->build([], [
            self::row(null, 1, '/A.epub', '2026-01-01', false),
            self::row(null, 2, '/B.epub', '2026-01-02', null),
        ]);

        $this->assertNull($result['not_in_shelves']->coverUrl);
        $this->assertSame([], $result['shelves']);
    }

    public function testTheCoverThatAnAdminChose(): void
    {
        $shelves = [$this->shelf(5, 'Overlord', '/Overlord'), $this->shelf(6, 'Saga', '/Saga')];
        $rows = [self::row(5, 1, '/Overlord/A.epub', '2026-01-01', true), self::row(6, 2, '/Saga/A.epub', '2026-01-01', true)];
        $metadata = [
            5 => new ShelfMetadata($shelves[0])->setCover(CoverSource::Upload, '0123456789abcdef'),
            6 => new ShelfMetadata($shelves[1]),
        ];

        $result = $this->builder()->build($shelves, $rows, $metadata)['shelves'];

        $this->assertSame([[null, 'https://books.test/media/cache/resolve/books_thumb/shelves/5/0123456789abcdef'], [2, 'https://books.test/media/cache/resolve/books_thumb/2']], array_map(static fn (ShelfSummary $shelf): array => [$shelf->coverBookId, $shelf->coverUrl], $result));
    }

    public function testTheRowsOfAShelfThatIsNotListedAreLeftOut(): void
    {
        $result = $this->builder()->build([$this->shelf(5, 'Overlord', '/Overlord')], [
            self::row(9, 1, '/Gone/A.epub', '2026-01-01'),
            self::row(5, 2, '/Overlord/A.epub', '2026-01-02'),
        ]);

        $this->assertSame(1, $result['shelves'][0]->booksCount);
        $this->assertSame(0, $result['not_in_shelves']->booksCount, 'A book of another shelf is not "in no shelf"');
    }

    public function testTheCoverVersionIsAppendedToTheThumbnailUrl(): void
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(static fn (string $path, string $filter): bool => "$path $filter" !== '3 books_cover');
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => match ($path) {
            '1' => "https://books.test/media/cache/resolve/$filter/1",
            default => "https://books.test/media/cache/resolve/$filter/$path?hash=x",
        });
        $generator = new BookCoverUrlGenerator($cacheManager);

        $this->assertSame('https://books.test/media/cache/resolve/books_cover/1?v=0a1b2c3d', $generator->url(1, '0a1b2c3d', BookMetadataNormalizer::FILTER_COVER));
        $this->assertSame('https://books.test/media/cache/resolve/books_thumb/2?hash=x&v=a%26b%3Dc', $generator->url(2, 'a&b=c', BookMetadataNormalizer::FILTER_THUMB), 'After a query string, encoded');
        $this->assertSame('https://books.test/media/cache/resolve/books_thumb/1', $generator->url(1, null, BookMetadataNormalizer::FILTER_THUMB), 'No version, nothing appended');
        $this->assertNull($generator->url(3, 'abc', BookMetadataNormalizer::FILTER_COVER), 'The browser would make it');
        $this->assertNotNull($generator->url(3, 'abc', BookMetadataNormalizer::FILTER_THUMB), 'Each image on its own');
    }
}
