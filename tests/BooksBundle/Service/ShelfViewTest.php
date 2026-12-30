<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\NextBookFinder;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * What the page of a shelf gets: where to go on reading, the series with their volumes, the cover and the metadata.
 */
class ShelfViewTest extends TestCase
{
    use ShelfSeriesTestTrait;

    private Library $library;
    private Shelf $shelf;
    private ?ShelfMetadata $metadata = null;

    /** @var array<string, Book> by path below the shelf */
    private array $books = [];

    /** @var array<string, array{float, ?\DateTime}> by path below the shelf */
    private array $progress = [];

    private bool $areCoversMade = true;

    protected function setUp(): void
    {
        $this->library = new Library()->setName('Novels');
        $this->shelf = new Shelf()->setName('Saga')->setPath('/Saga')->setLibrary($this->library);
        self::setId($this->library, 3);
        self::setId($this->shelf, 5);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: array<string, array{float, ?string}>, 2: ?array{string, float}, 3?: list<string>}>
     */
    public static function places(): iterable
    {
        $volumes = ['Vol 1.epub', 'Vol 2.epub', 'Vol 3.epub'];

        yield 'nothing read' => [$volumes, [], null];
        yield 'halfway' => [$volumes, ['Vol 1.epub' => [1, '2026-12-01'], 'Vol 2.epub' => [0.4, '2026-12-02']], ['Vol 2.epub', 0.4]];
        yield 'the next volume' => [$volumes, ['Vol 1.epub' => [1, '2026-12-02'], 'Vol 3.epub' => [0.4, '2026-12-01']], ['Vol 2.epub', 0.0]];
        yield 'the one left halfway, when no volume follows' => [$volumes, ['Vol 2.epub' => [0.4, '2026-12-01'], 'Vol 3.epub' => [1, '2026-12-02']], ['Vol 2.epub', 0.4]];
        yield 'all read' => [$volumes, ['Vol 1.epub' => [1, '2026-12-01'], 'Vol 2.epub' => [1, '2026-12-02'], 'Vol 3.epub' => [1, '2026-12-03']], null];
        // In the next two something is left: the page says which one
        yield 'marked as read without being opened' => [$volumes, ['Vol 1.epub' => [1, null], 'Vol 2.epub' => [1, null]], null];
        yield 'only a book of a sub-folder is left' => [['Vol 1.epub', 'Side/Vol 1.epub'], ['Vol 1.epub' => [1, '2026-12-01']], null];
        yield 'the file of the next one is gone' => [$volumes, ['Vol 1.epub' => [1, '2026-12-01']], ['Vol 3.epub', 0.0], ['Vol 2.epub']];
        yield 'the file of the one read last is gone' => [$volumes, ['Vol 1.epub' => [0.3, '2026-12-01'], 'Vol 2.epub' => [0.4, '2026-12-02']], ['Vol 3.epub', 0.0], ['Vol 2.epub']];
        yield 'every file is gone' => [$volumes, ['Vol 1.epub' => [0.3, '2026-12-01']], null, $volumes];
    }

    /**
     * @param list<string>                           $books
     * @param array<string, array{float, ?string}> $read
     * @param ?array{string, float}                  $expected
     * @param list<string>                           $missing
     */
    #[DataProvider('places')]
    public function testWhereToGoOn(array $books, array $read, ?array $expected, array $missing = []): void
    {
        foreach ($books as $path) {
            $this->book($path)->setMissing(in_array($path, $missing, true));
        }
        foreach ($read as $path => [$fraction, $when]) {
            $this->progress[$path] = [$fraction, $when === null ? null : new \DateTime($when)];
        }

        $this->assertSame(
            $expected === null ? null : ['book_id' => $this->books[$expected[0]]->getId(), 'title' => $expected[0], 'fraction' => $expected[1]],
            $this->detail()['continue'],
        );
    }

    public function testWhatWasRead(): void
    {
        foreach (['Vol 1.epub', 'Vol 2.epub', 'Vol 3.epub'] as $path) {
            $this->book($path);
        }
        $this->progress = ['Vol 1.epub' => [1.0, null], 'Vol 2.epub' => [1.0, $last = new \DateTime('2026-12-02')], 'Vol 3.epub' => [0.5, new \DateTime('2026-12-01')]];

        $detail = $this->detail();

        $this->assertSame([2, $last], [$detail['read_count'], $detail['last_read']]);
    }

    public function testTheSeriesOfTheShelf(): void
    {
        self::addSeries($this->shelf, 677, 'Saga', ['Saga, Vol. 1' => 20200101, 'Saga, Vol. 2' => 20210101, 'Saga, Vol. 3' => 20270112]);
        self::addSeries($this->shelf, 8, 'Saga: Prequel', ['Saga: Prequel, Vol. 1' => 20200101], 'prequel');
        self::addSeries($this->shelf, 9, 'Fanbook', ['Fanbook, Vol. 1' => 20200101, 'Fanbook, Vol. 2' => 20210301, 'Fanbook, Vol. 3' => 20270101], null);
        self::addSeries($this->shelf, 10, 'Taken away', relation: 'sequel')->setHidden(true);
        $main = $this->book('Saga - Vol 1.epub');
        $fanbook = $this->book('Extra/Vol 1.epub', 'Fanbook, Vol. 1');
        $this->book('Tale.epub');

        $detail = $this->detail();

        $new = [['title' => 'Saga, Vol. 2', 'date' => '2021-01-01'], ['title' => 'Fanbook, Vol. 2', 'date' => '2021-03-01']];
        $upcoming = [['title' => 'Saga, Vol. 3', 'date' => '2027-01-12'], ['title' => 'Fanbook, Vol. 3', 'date' => '2027-01-01']];
        $this->assertSame([
            ['ranobedb_id' => 677, 'title' => 'Saga', 'url' => 'https://ranobedb.org/series/677', 'relation' => 'main', 'manual' => false, 'owned' => 1, 'total' => 2, 'book_ids' => [$main->getId()], 'new_volumes' => [$new[0]], 'upcoming_volumes' => [$upcoming[0]]],
            ['ranobedb_id' => 9, 'title' => 'Fanbook', 'url' => 'https://ranobedb.org/series/9', 'relation' => null, 'manual' => true, 'owned' => 1, 'total' => 2, 'book_ids' => [$fanbook->getId()], 'new_volumes' => [$new[1]], 'upcoming_volumes' => [$upcoming[1]]],
            ['ranobedb_id' => 8, 'title' => 'Saga: Prequel', 'url' => 'https://ranobedb.org/series/8', 'relation' => 'prequel', 'manual' => false, 'owned' => 0, 'total' => 1, 'book_ids' => [], 'new_volumes' => [], 'upcoming_volumes' => []],
        ], $detail['series'], 'The ones without any book last');
        $this->assertSame([$new, array_reverse($upcoming)], [$detail['new_volumes'], $detail['upcoming_volumes']], 'The ones to come by date');
    }

    public function testTheCoverOfTheMainSeries(): void
    {
        self::addSeries($this->shelf, 677, 'Saga', ['Saga, Vol. 1' => 20200101]);
        $this->book('Fanbook.epub')->getBookMetadata()->setCoverEntry('cover.jpg', 'abc');
        $this->book('Part 1/Saga - Vol 1.epub')->getBookMetadata()->setCoverEntry('cover.jpg', 'def');
        $id = $this->books['Part 1/Saga - Vol 1.epub']->getId();

        $this->assertSame(["/books_cover/$id?v=def", $id, CoverSource::Page], $this->cover());
    }

    public function testTheCoverOfTheFirstBookThatHasOneOrTheChosenOne(): void
    {
        $this->assertSame([null, null, CoverSource::Page], $this->cover(), 'No book');

        $this->book('Vol 1.epub');
        $this->book('Vol 2.epub')->getBookMetadata()->setCoverEntry('cover.jpg', 'abc');
        $this->book('Vol 3.epub')->getBookMetadata()->setCoverEntry('cover.jpg', 'def');
        $id = $this->books['Vol 2.epub']->getId();

        $this->assertSame(["/books_cover/$id?v=abc", $id, CoverSource::Page], $this->cover());

        $this->areCoversMade = false;
        $this->assertSame([null, $id, CoverSource::Page], $this->cover(), 'The page waits for it');

        $this->metadata = new ShelfMetadata($this->shelf)->setCover(CoverSource::Upload, '0123456789abcdef');
        $this->assertSame(['/books_cover/shelves/5/0123456789abcdef', null, CoverSource::Upload], $this->cover(), 'The one an admin chose is ready');
    }

    public function testAShelfWithoutMetadata(): void
    {
        $detail = $this->detail();

        $this->assertSame(['id' => 5, 'name' => 'Saga', 'path' => '/Saga', 'missing' => false, 'ranobedb_id' => null, 'ranobedb_manual' => false, 'original_url' => null, 'translation_group' => null], array_slice($detail, 0, 8));
        $this->assertSame([0, null, [], [], null, null], [$detail['read_count'], $detail['last_read'], $detail['series'], $detail['new_volumes'], $detail['match'], $detail['metadata']]);
    }

    public function testTheMetadataOfTheShelf(): void
    {
        $this->shelf->setMissing(true)->setMangabakaId(84752)->setOriginalUrl('https://example.org/saga')->setTranslationGroup('Some group');
        $this->metadata = new ShelfMetadata($this->shelf)
            ->fill(new MetadataSeries(84752, 'Saga', type: 'novel', status: MetadataStatus::Completed, totalVolumes: 12, authors: ['Aki Author'], description: 'A text.'), $fetched = new \DateTimeImmutable('2026-12-30'))
            ->setMatch(true, $fetched)
            ->lock('year');

        $detail = $this->detail();

        $this->assertSame([true, 'https://example.org/saga', 'Some group'], [$detail['missing'], $detail['original_url'], $detail['translation_group']]);
        $this->assertSame(['mangabaka_id' => 84752, 'url' => 'https://mangabaka.org/84752', 'manual' => true, 'links' => []], $detail['match']);
        $this->assertSame(['novel', MetadataStatus::Completed, 12, ['Aki Author'], 'A text.', $fetched, ['year']], [
            $detail['metadata']['type'], $detail['metadata']['status'], $detail['metadata']['total_volumes'], $detail['metadata']['authors'], $detail['metadata']['description'], $detail['metadata']['fetched'], $detail['metadata']['locked'],
        ]);
    }

    private static function setId(object $entity, int $id): void
    {
        new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
    }

    private function book(string $path, ?string $title = null): Book
    {
        $book = new Book()->setUrl("/Saga/$path")->setLibrary($this->library)->setShelf($this->shelf)->setBookMetadata(new BookMetadata()->setTitle($title));
        self::setId($book, 11 + count($this->books));

        return $this->books[$path] = $book;
    }

    /**
     * @return array{?string, ?int, CoverSource}
     */
    private function cover(): array
    {
        $detail = $this->detail();

        return [$detail['cover_url'], $detail['cover_book_id'], $detail['cover_source']];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(): array
    {
        $books = $this->createStub(BookRepository::class);
        $books->method('findByShelf')->willReturnCallback(function (): array {
            $byPath = $this->books;
            ksort($byPath);

            return array_values($byPath);
        });
        $progress = $this->createStub(BookProgressRepository::class);
        $progress->method('findBegun')->willReturnCallback(function (User $user, ?Shelf $shelf): array {
            $this->assertSame($this->shelf, $shelf);
            $rows = array_map(fn (string $path, array $row): array => ['id' => $this->books[$path]->getId(), 'fraction' => (float) $row[0], 'lastRead' => $row[1]], array_keys($this->progress), $this->progress);
            usort($rows, static fn (array $a, array $b): int => $b['lastRead'] <=> $a['lastRead']);

            return $rows;
        });
        $metadata = $this->createStub(ShelfMetadataRepository::class);
        $metadata->method('find')->willReturnCallback(fn (int $id): ?ShelfMetadata => $id === 5 ? $this->metadata : null);
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturnCallback(fn (): bool => $this->areCoversMade);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "/$filter/$path");

        return new ShelfView($books, $progress, $metadata, new NextBookFinder($books, new BookFolderGrouper()), new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-30'))), new BookCoverUrlGenerator($cacheManager))->detail(new User(), $this->shelf);
    }
}
