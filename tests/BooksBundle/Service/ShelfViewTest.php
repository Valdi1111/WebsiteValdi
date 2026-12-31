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
 * What the page of a shelf gets: where to go on reading, the series with their volumes, the cover, the metadata, and what is
 * known of the sub-folders.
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
        self::addSeries($this->shelf, 9, 'Fanbook', ['Fanbook, Vol. 1' => 20200101, 'Fanbook, Vol. 2' => 20200201, 'Fanbook, Vol. 3' => 20200301, 'Fanbook, Vol. 4' => 20210301, 'Fanbook, Vol. 5' => 20270101], 'side story');
        self::addSeries($this->shelf, 10, 'Chosen for a folder that is gone', relation: null);
        $main = $this->book('Saga - Vol 1.epub');
        $this->book('Extra/Vol 1.epub', 'Fanbook, Vol. 1');
        $this->book('Extra/Vol 3.epub', 'Fanbook, Vol. 3');
        $this->book('Tale.epub');

        $detail = $this->detail();

        $this->assertSame(['owned' => 1, 'total' => 2, 'book_ids' => [$main->getId()]], $detail['main_series']);
        $this->assertSame([['ranobedb_id' => 8, 'title' => 'Saga: Prequel', 'url' => 'https://ranobedb.org/series/8', 'relation' => 'prequel', 'total' => 1]], $detail['other_series'], 'Only the related ones without any book');
        $this->assertSame([['title' => 'Saga, Vol. 2', 'date' => '2021-01-01', 'url' => 'https://ranobedb.org/series/677'], ['title' => 'Fanbook, Vol. 4', 'date' => '2021-03-01', 'url' => 'https://ranobedb.org/series/9']], $detail['new_volumes'], 'Each with its own series');
        $this->assertSame([['title' => 'Fanbook, Vol. 2', 'date' => '2020-02-01', 'url' => 'https://ranobedb.org/series/9']], $detail['skipped_volumes']);
        $this->assertSame([['title' => 'Fanbook, Vol. 5', 'date' => '2027-01-01', 'url' => 'https://ranobedb.org/series/9'], ['title' => 'Saga, Vol. 3', 'date' => '2027-01-12', 'url' => 'https://ranobedb.org/series/677']], $detail['upcoming_volumes'], 'By date');
    }

    public function testTheSubFoldersOfTheShelf(): void
    {
        self::addSeries($this->shelf, 677, 'Saga', ['Saga: Part 1 Vol. 1' => 20200101, 'Saga: Part 2 Vol. 1' => 20210101, 'Saga: Part 2 Vol. 2' => 20210201, 'Saga: Part 2 Vol. 3' => 20210301, 'Saga: Part 2 Vol. 4' => 20210401]);
        self::addSeries($this->shelf, 9, 'Fanbook', ['Fanbook, Vol. 1' => 20200101], 'side story');
        $this->shelf->findOrNewPart('Extra')->setRanobedbId(9)->setMangabakaId(7)->setOriginalUrl('https://example.org/extra')->setTranslationGroup('Some group')
            ->fill(new MetadataSeries(7, 'Fanbook', year: 2020, rating: 80.0, description: 'A text.'), new \DateTimeImmutable('2026-12-30'))->setMatch(true, null);
        $this->shelf->findOrNewPart('Gone')->setMangabakaId(8);
        $root = $this->book('Saga - Part 1 Vol 1.epub', 'Saga: Part 1 Vol. 1');
        $this->book('Extra/a.epub', 'Tales');
        $this->book('Part 2/Vol 1.epub', 'Saga: Part 2 Vol. 1');
        $this->book('Part 2/Vol 3.epub', 'Saga: Part 2 Vol. 3');
        $this->book('Unknown/b.epub', 'Tales');

        $sections = $this->view()->sections($this->shelf, $this->booksByPath());

        $this->assertSame([['Saga', '/Saga', null, [$root]], ['Extra', '/Saga/Extra'], ['Part 2', '/Saga/Part 2'], ['Unknown', '/Saga/Unknown']], [
            array_values($sections[0]), ...array_map(static fn (array $section): array => [$section['name'], $section['folder']], array_slice($sections, 1)),
        ]);
        $this->assertSame([
            'ranobedb' => ['id' => 9, 'title' => 'Fanbook', 'url' => 'https://ranobedb.org/series/9', 'manual' => true],
            'owned' => 0,
            'total' => 1,
            'new_volumes' => [],
            'skipped_volumes' => [],
            'original_url' => 'https://example.org/extra',
            'translation_group' => 'Some group',
            'match' => ['mangabaka_id' => 7, 'url' => 'https://mangabaka.org/7', 'manual' => true, 'links' => []],
        ], array_diff_key($sections[1]['part'], ['metadata' => true]));
        $this->assertSame(['A text.', 2020, 80.0], [$sections[1]['part']['metadata']['description'], $sections[1]['part']['metadata']['year'], $sections[1]['part']['metadata']['rating']]);
        $this->assertSame([
            'ranobedb' => ['id' => 677, 'title' => 'Saga', 'url' => 'https://ranobedb.org/series/677', 'manual' => false],
            'owned' => 2,
            'total' => 4,
            'new_volumes' => [['title' => 'Saga: Part 2 Vol. 4', 'date' => '2021-04-01']],
            'skipped_volumes' => [['title' => 'Saga: Part 2 Vol. 2', 'date' => '2021-02-01']],
            'original_url' => null,
            'translation_group' => null,
            'match' => null,
            'metadata' => null,
        ], $sections[2]['part'], 'Its titles say the series, and nobody wrote anything');
        $this->assertSame([null, null, null, [], []], array_slice(array_values($sections[3]['part']), 0, 5));
        $this->assertSame(array_diff_key($sections[2], ['books' => true]), $this->view()->section($this->shelf, 'Part 2'));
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
        $this->assertSame([0, null, null, [], [], [], null, null], [$detail['read_count'], $detail['last_read'], $detail['main_series'], $detail['other_series'], $detail['new_volumes'], $detail['skipped_volumes'], $detail['match'], $detail['metadata']]);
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
        return $this->view()->detail(new User(), $this->shelf);
    }

    /**
     * @return list<Book>
     */
    private function booksByPath(): array
    {
        $byPath = $this->books;
        ksort($byPath);

        return array_values($byPath);
    }

    private function view(): ShelfView
    {
        $books = $this->createStub(BookRepository::class);
        $books->method('findByShelf')->willReturnCallback(fn (): array => $this->booksByPath());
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

        return new ShelfView($books, $progress, $metadata, new NextBookFinder($books, new BookFolderGrouper()), new BookFolderGrouper(), new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-30'))), new BookCoverUrlGenerator($cacheManager));
    }
}
