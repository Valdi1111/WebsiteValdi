<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\Api\BookListQuery;
use App\BooksBundle\Model\BookListSort;
use App\BooksBundle\Model\BookReadStatus;
use App\BooksBundle\Repository\BookRepository;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Parameter;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the library lists (BookRepository) as Doctrine reads them, without a database:
 * - search() ("All books"): for every sort in both directions, every read status, the books in no shelf or in one
 *   shelf, with and without search words, the four queries (the page, the count of the books that match, the count
 *   of the library, the count of its missing books) compile against the mapping without Doctrine deprecations; the
 *   progress is joined on the current user in the join condition (a WHERE would drop the books only other users have read); the bound parameters match
 *   the placeholders of each DQL; LIKE wildcards in a search word are escaped; the page has the offset and the limit;
 *   the metadata of the shelf are joined only for a filter that needs them;
 * - getWithPath() (the books of a new shelf): LIKE wildcards of the folder are escaped, the metadata and the shelf come
 *   with the books, and the books the collation takes for the folder ("/abc" for "/Abc") are left out;
 * - findByShelf(), findNotInShelves(), shelfStatistics(), findIdsWithCover() (the books with a cover, by id), findIds()
 *   (the books to refresh), getFilePaths() (the id and path of every book of the library), setMissing() and
 *   getRelinkKeys() compile too;
 * - findByPath(): the book of a folder that the collation takes for another one is not the one of the file.
 */
class BookRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    /** Results of the counts, told apart by their DQL */
    private const string MATCHING_COUNT = '5';
    private const string LIBRARY_COUNT = '9';
    private const string MISSING_COUNT = '2';

    /** @var array<int, array<string, mixed>> bound parameters (name => value) of each recorded DQL, by index */
    private array $recordedParameters = [];

    /** @var array<int, array{first: ?int, max: ?int}> offset and limit of each recorded DQL, by index */
    private array $recordedLimits = [];

    /** @var list<Book> what the queries of searchRegistry() that return entities find */
    private array $foundBooks = [];

    /**
     * Like RepositoryDqlTrait::recordingRegistry(), and also records the parameters, the offset and the limit given to
     * each query, and answers the counts of search() with different numbers.
     */
    private function searchRegistry(): ManagerRegistry
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(Book::class));
        $entityManager->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($entityManager));
        $entityManager->method('createQuery')->willReturnCallback(function (string $dql): Query {
            $this->recordedDql[] = $dql;
            $index = count($this->recordedDql) - 1;
            $this->recordedParameters[$index] = [];
            $this->recordedLimits[$index] = ['first' => null, 'max' => null];

            $query = $this->createStub(Query::class);
            $query->method('setParameters')->willReturnCallback(function (ArrayCollection|array $parameters) use ($query, $index): Query {
                foreach ($parameters as $parameter) {
                    $this->assertInstanceOf(Parameter::class, $parameter);
                    $this->recordedParameters[$index][$parameter->getName()] = $parameter->getValue();
                }

                return $query;
            });
            $query->method('setFirstResult')->willReturnCallback(function (int $first) use ($query, $index): Query {
                $this->recordedLimits[$index]['first'] = $first;

                return $query;
            });
            $query->method('setMaxResults')->willReturnCallback(function (?int $max) use ($query, $index): Query {
                $this->recordedLimits[$index]['max'] = $max;

                return $query;
            });
            $query->method('setHint')->willReturnSelf();
            $query->method('getResult')->willReturn($this->foundBooks);
            $query->method('getArrayResult')->willReturn([]);
            $query->method('getSingleScalarResult')->willReturn(match (true) {
                str_contains($dql, 'COUNT(DISTINCT') => self::MATCHING_COUNT,
                str_contains($dql, 'b.missing') => self::MISSING_COUNT,
                default => self::LIBRARY_COUNT,
            });

            return $query;
        });

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        return $registry;
    }

    private function library(): Library
    {
        $library = (new Library())->setName('Test library')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);

        return $library;
    }

    private function user(): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);

        return $user;
    }

    /**
     * Runs search() on the recording registry and checks what every combination shares: the four queries in their
     * order, the user in the join, the parameters, the counts and the page limits. Returns the first three DQL.
     *
     * @return array{page: string, count: string, total: string}
     */
    private function assertSearch(BookListQuery $query, MetadataFilter $metadata = new MetadataFilter()): array
    {
        $library = $this->library();
        $user = $this->user();

        $result = (new BookRepository($this->searchRegistry()))->search($library, $user, $query, $metadata);

        $this->assertSame(['books' => [], 'books_count' => 5, 'total_count' => 9, 'missing_count' => 2], $result, 'Each count comes from its own query, as an int');
        $this->assertCount(4, $this->recordedDql, 'The page, the count of the matching books, the count of the library, the count of its missing books');
        [$page, $count, $total, $missing] = $this->recordedDql;

        // The page
        $this->assertStringStartsWith('SELECT b, bm', $page);
        $this->assertStringContainsString('LEFT JOIN b.bookMetadata bm', $page);
        $this->assertStringContainsString('ORDER BY', $page);
        $this->assertSame(['first' => $query->offset, 'max' => $query->limit], $this->recordedLimits[0]);

        // The matching books: the same joins and filters, no sort, no page
        $this->assertStringStartsWith('SELECT COUNT(DISTINCT b.id) FROM', $count);
        $this->assertStringNotContainsString('ORDER BY', $count);
        $this->assertSame(['first' => 0, 'max' => null], $this->recordedLimits[1]);
        $this->assertSame($this->whereOf($page), $this->whereOf($count), 'Both queries filter the same way');

        foreach (['page' => $page, 'count' => $count] as $name => $dql) {
            $this->assertStringContainsString('LEFT JOIN b.bookProgresses bp WITH bp.user = :user', $dql, "$name: the user is in the join condition");
            $this->assertStringNotContainsString('bp.user', $this->whereOf($dql), "$name: the user is not in the WHERE, where it would drop the books only others have read");
            $this->assertSame($library, $this->recordedParameters[$name === 'page' ? 0 : 1]['library']);
            $this->assertSame($user, $this->recordedParameters[$name === 'page' ? 0 : 1]['user']);
        }

        // The library: no join, no filter
        $this->assertSame('SELECT COUNT(b.id) FROM App\BooksBundle\Entity\Book b WHERE b.library = :library', $total);
        $this->assertSame(['library' => $library], $this->recordedParameters[2]);
        $this->assertSame("$total AND b.missing = :missing", $missing, 'Whatever the filters');
        $this->assertSame(['library' => $library, 'missing' => true], $this->recordedParameters[3]);

        foreach ($this->recordedDql as $index => $dql) {
            $this->assertParametersMatchPlaceholders($dql, $this->recordedParameters[$index]);
            $compiled = $this->compile($dql);
            $this->assertSame([], $compiled['deprecations'], "No Doctrine deprecation in: $dql");
            $this->assertStringContainsString('FROM book ', $compiled['sql']);
            if ($index < 2) {
                $this->assertUserIsInTheJoinOnly($compiled['sql']);
            }
        }

        return ['page' => $page, 'count' => $count, 'total' => $total];
    }

    /**
     * @return array{sql: string, deprecations: array<string, int>}
     */
    private function compile(string $dql): array
    {
        // The repository keeps string literals out of its DQL: compiling one would need a database connection
        $this->assertStringNotContainsString("'", $dql);

        return $this->compileDql($dql);
    }

    /**
     * Every :placeholder has a value, and every value a placeholder: Doctrine refuses both mistakes, but only when
     * the query runs.
     *
     * @param array<string, mixed> $parameters
     */
    private function assertParametersMatchPlaceholders(string $dql, array $parameters): void
    {
        preg_match_all('/:(\w+)/', $dql, $matches);
        $placeholders = array_values(array_unique($matches[1]));
        sort($placeholders);
        $names = array_keys($parameters);
        sort($names);
        $this->assertSame($placeholders, $names, "Parameters of: $dql");
    }

    /**
     * In the SQL too, the user filters the progress join and not the rows.
     */
    private function assertUserIsInTheJoinOnly(string $sql): void
    {
        $this->assertMatchesRegularExpression('/LEFT JOIN book_progress (\w+) ON \w+\.id = \1\.book_id AND \(\1\.user_id = \?\)/', $sql);
        $where = substr($sql, (int) strpos($sql, ' WHERE '));
        $this->assertStringNotContainsString('user_id', $where);
    }

    private function whereOf(string $dql): string
    {
        $start = strpos($dql, ' WHERE ');
        $this->assertNotFalse($start, "No WHERE in: $dql");
        $end = strpos($dql, ' ORDER BY ', $start);

        return $end === false ? substr($dql, $start) : substr($dql, $start, $end - $start);
    }

    private function orderByOf(string $dql): string
    {
        $start = strpos($dql, ' ORDER BY ');
        $this->assertNotFalse($start, "No ORDER BY in: $dql");

        return substr($dql, $start + strlen(' ORDER BY '));
    }

    /**
     * @return iterable<string, array{BookListSort, ?string, bool}>
     */
    public static function sorts(): iterable
    {
        foreach (BookListSort::cases() as $sort) {
            foreach ([null, 'asc', 'desc'] as $order) {
                foreach ([false, true] as $filtered) {
                    yield sprintf('%s %s%s', $sort->value, $order ?? 'default', $filtered ? ' filtered' : '') => [$sort, $order, $filtered];
                }
            }
        }
    }

    /**
     * The ORDER BY of each sort, "D" standing for the direction; the book id always breaks the ties.
     */
    private static function expectedOrderBy(BookListSort $sort, string $direction): string
    {
        $orderBy = match ($sort) {
            BookListSort::Recent => 'sortRecent D',
            BookListSort::Added => 'b.created D',
            BookListSort::Title => 'sortNoTitle ASC, bm.title D, b.url D',
            // The books without an author or a series stay last whatever the direction
            BookListSort::Author => 'sortNoAuthor ASC, bm.creator D, bm.series D, bm.seriesIndex D, bm.title D',
            BookListSort::Series => 'sortNoSeries ASC, bm.series D, bm.seriesIndex D, bm.title D',
            BookListSort::Progress => 'sortProgress D, sortRecent D',
            BookListSort::Path => 'b.url D',
        };

        return str_replace(' D', ' ' . $direction, $orderBy . ', b.id D');
    }

    #[DataProvider('sorts')]
    public function testEverySortCompilesInBothDirections(BookListSort $sort, ?string $order, bool $filtered): void
    {
        $query = $filtered
            ? new BookListQuery(limit: 30, offset: 60, q: 'over lord', sort: $sort, order: $order, status: BookReadStatus::Reading, shelf: '12')
            : new BookListQuery(sort: $sort, order: $order);

        $dql = $this->assertSearch($query);

        $direction = $order === null ? ($sort->defaultDirection() === \SortDirection::Ascending ? 'ASC' : 'DESC') : strtoupper($order);
        $this->assertSame(self::expectedOrderBy($sort, $direction), $this->orderByOf($dql['page']));
        $this->assertSame($filtered ? 8 : 0, substr_count($dql['page'], ' LIKE :term'), 'Each of the two words is searched in four fields');
    }

    public function testTheNaturalDirectionOfEachSort(): void
    {
        $descending = array_filter(BookListSort::cases(), static fn (BookListSort $sort): bool => $sort->defaultDirection() === \SortDirection::Descending);

        $this->assertSame([BookListSort::Recent, BookListSort::Added, BookListSort::Progress], array_values($descending), 'The dates and the progress newest first, the texts A to Z');
    }

    /**
     * @return iterable<string, array{?BookReadStatus, ?string, ?string}>
     */
    public static function filters(): iterable
    {
        foreach ([null, ...BookReadStatus::cases()] as $status) {
            foreach ([null, BookListQuery::SHELF_NONE, '12'] as $shelf) {
                foreach ([null, 'over lord'] as $q) {
                    yield sprintf('status %s, shelf %s, %s', $status->value ?? 'any', $shelf ?? 'any', $q === null ? 'no search' : 'search') => [$status, $shelf, $q];
                }
            }
        }
    }

    #[DataProvider('filters')]
    public function testEveryFilterCompiles(?BookReadStatus $status, ?string $shelf, ?string $q): void
    {
        $dql = $this->assertSearch(new BookListQuery(q: $q, status: $status, shelf: $shelf));
        $where = $this->whereOf($dql['page']);
        $parameters = $this->recordedParameters[0];

        $statusCondition = match ($status) {
            BookReadStatus::Unread => '(bp.fraction IS NULL OR bp.fraction <= 0)',
            BookReadStatus::Reading => 'bp.fraction > 0 AND bp.fraction < 1',
            BookReadStatus::Read => 'bp.fraction >= 1',
            BookReadStatus::Missing => 'b.missing = :missing',
            null => null,
        };
        if ($statusCondition === null) {
            $this->assertStringNotContainsString('bp.fraction', $where);
            $this->assertStringNotContainsString('b.missing', $where, 'The missing books are in the list');
        } else {
            $this->assertStringContainsString($statusCondition, $where);
        }

        match ($shelf) {
            null => $this->assertStringNotContainsString('shelf', $where),
            BookListQuery::SHELF_NONE => $this->assertStringContainsString('b.shelf IS NULL', $where),
            default => $this->assertStringContainsString('IDENTITY(b.shelf) = :shelf', $where),
        };
        if ($shelf === '12') {
            $this->assertSame(12, $parameters['shelf'], 'The shelf id is bound as an int');
        } else {
            $this->assertArrayNotHasKey('shelf', $parameters);
        }

        if ($q === null) {
            $this->assertStringNotContainsString('LIKE', $where);
        } else {
            $this->assertStringContainsString('(bm.title LIKE :term0 OR bm.creator LIKE :term0 OR bm.series LIKE :term0 OR b.url LIKE :term0)', $where);
            $this->assertStringContainsString('(bm.title LIKE :term1 OR bm.creator LIKE :term1 OR bm.series LIKE :term1 OR b.url LIKE :term1)', $where);
            $this->assertSame('%over%', $parameters['term0']);
            $this->assertSame('%lord%', $parameters['term1']);
        }
    }

    public function testTheMetadataOfTheShelf(): void
    {
        $filter = new MetadataFilter('Comedy,100%', 'Aki Author', MetadataStatus::Releasing, ContentRating::Safe, false);
        foreach ($this->assertSearch(new BookListQuery(q: 'lord', status: BookReadStatus::Read), $filter) as $name => $dql) {
            $this->assertSame($name !== 'total', str_contains($dql, 'INNER JOIN App\BooksBundle\Entity\ShelfMetadata sm ON sm.shelf = b.shelf'));
        }

        $this->assertStringContainsString('bp.fraction >= 1 AND sm.genres LIKE :genre0 AND sm.genres LIKE :genre1 AND sm.authors LIKE :author AND sm.status = :seriesStatus AND sm.contentRating = :contentRating AND sm.licensed = :licensed', $this->whereOf($this->recordedDql[0]));
        $this->assertSame('%"100\%"%', $this->recordedParameters[0]['genre1']);

        $this->recordedDql = [];
        $this->assertStringNotContainsString('ShelfMetadata', $this->assertSearch(new BookListQuery(q: 'lord'))['page'], 'A book in no shelf stays in the list');
    }

    public function testTheLikeWildcardsOfASearchWordAreEscaped(): void
    {
        $this->assertSearch(new BookListQuery(q: '50%_off a\\b'));

        $this->assertSame('%50\\%\\_off%', $this->recordedParameters[0]['term0'], '"%" and "_" match themselves');
        $this->assertSame('%a\\\\b%', $this->recordedParameters[0]['term1'], 'A backslash matches itself');
        $this->assertSame($this->recordedParameters[0]['term0'], $this->recordedParameters[1]['term0'], 'The count searches the same words');
    }

    public function testOnlyTheFirstEightWordsAreSearched(): void
    {
        $dql = $this->assertSearch(new BookListQuery(q: 'one two three four five six seven eight nine ten'));

        $this->assertStringContainsString(':term7', $dql['page']);
        $this->assertStringNotContainsString(':term8', $dql['page']);
        $this->assertSame('%eight%', $this->recordedParameters[0]['term7']);
    }

    public function testTheBooksOfAShelfCompile(): void
    {
        $shelf = (new Shelf())->setPath('/Overlord')->setName('Overlord');
        $repository = new BookRepository($this->recordingRegistry(Book::class));

        $this->assertSame([], $repository->findByShelf($shelf));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertSame('SELECT b, bm FROM App\BooksBundle\Entity\Book b LEFT JOIN b.bookMetadata bm WHERE b.shelf = :shelf ORDER BY b.url ASC', $dql);
        $compiled = $this->compileDql($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertStringContainsString('FROM book ', $compiled['sql']);
    }

    public function testTheBooksInNoShelfCompile(): void
    {
        $repository = new BookRepository($this->recordingRegistry(Book::class));

        $this->assertSame([], $repository->findNotInShelves($this->library()));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertSame('SELECT b, bm FROM App\BooksBundle\Entity\Book b LEFT JOIN b.bookMetadata bm WHERE b.library = :library AND b.shelf IS NULL ORDER BY b.url ASC', $dql);
        $compiled = $this->compileDql($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertStringContainsString('shelf_id IS NULL', $compiled['sql']);
    }

    public function testTheBooksBelowAFolder(): void
    {
        $library = $this->library();
        $below = [(new Book())->setUrl('/50%_A\\b/Vol 1.epub'), (new Book())->setUrl('/50%_A\\b/Part 2/Vol 1.epub')];
        // What a LIKE that ignores letter case and accents also finds: other folders on disk
        $this->foundBooks = [(new Book())->setUrl('/50%_a\\b/Vol 1.epub'), ...$below, (new Book())->setUrl('/50%_À\\b/Vol 1.epub')];
        $repository = new BookRepository($this->searchRegistry());

        $this->assertSame($below, $repository->getWithPath($library, '/50%_A\\b'));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertSame('SELECT b, bm, s FROM App\BooksBundle\Entity\Book b LEFT JOIN b.bookMetadata bm LEFT JOIN b.shelf s WHERE b.library = :library AND b.url LIKE :path ORDER BY b.url ASC', $dql);
        $this->assertSame(['library' => $library, 'path' => '/50\\%\\_A\\\\b/%'], $this->recordedParameters[0], 'The wildcards of the folder match themselves');
        $this->assertParametersMatchPlaceholders($dql, $this->recordedParameters[0]);
        $compiled = $this->compile($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertStringContainsString('LEFT JOIN book_shelf ', $compiled['sql']);
    }

    public function testTheBooksWithACoverCompile(): void
    {
        $repository = new BookRepository($this->searchRegistry());

        $this->assertSame([], $repository->findIdsWithCover());

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertSame('SELECT b.id FROM App\BooksBundle\Entity\Book b INNER JOIN b.bookMetadata bm WHERE bm.cover = :cover ORDER BY b.id ASC', $dql);
        $this->assertSame(['cover' => true], $this->recordedParameters[0]);
        $this->assertParametersMatchPlaceholders($dql, $this->recordedParameters[0]);
        $compiled = $this->compile($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertStringContainsString('FROM book ', $compiled['sql']);
    }

    /**
     * @return iterable<string, array{?list<int>, ?string, string, array<string, mixed>}>
     */
    public static function booksToRefresh(): iterable
    {
        yield 'all of them' => [null, null, '', []];
        yield 'some' => [[7, 8], null, ' AND b.id IN (:ids)', ['ids' => [7, 8]]];
        yield 'none' => [[], null, ' AND b.id IN (:ids)', ['ids' => []]];
        yield 'a shelf' => [null, '5', ' AND IDENTITY(b.shelf) = :shelf', ['shelf' => 5]];
        yield 'in no shelf' => [null, 'none', ' AND b.shelf IS NULL', []];
    }

    /**
     * @param ?list<int>           $ids
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('booksToRefresh')]
    public function testTheIdsOfTheBooksToRefreshCompile(?array $ids, ?string $shelf, string $where, array $parameters): void
    {
        $library = $this->library();
        $repository = new BookRepository($this->searchRegistry());

        $this->assertSame([], $repository->findIds($library, $ids, $shelf));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertSame("SELECT b.id FROM App\BooksBundle\Entity\Book b WHERE b.library = :library$where ORDER BY b.url ASC", $dql);
        $this->assertSame(['library' => $library] + $parameters, $this->recordedParameters[0]);
        $compiled = $this->compile($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertStringContainsString('FROM book ', $compiled['sql']);
    }

    public function testTheFilePathsOfALibraryCompile(): void
    {
        $library = $this->library();
        $repository = new BookRepository($this->searchRegistry());

        $this->assertSame([], $repository->getFilePaths($library));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertSame('SELECT b.id, b.url, b.missing FROM App\BooksBundle\Entity\Book b WHERE b.library = :library ORDER BY b.id ASC', $dql);
        $this->assertSame(['library' => $library], $this->recordedParameters[0]);
        $compiled = $this->compile($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertStringContainsString('FROM book ', $compiled['sql']);
    }

    public function testTheBooksWhoseFileIsMissing(): void
    {
        $repository = new BookRepository($this->searchRegistry());

        $repository->setMissing([], true);
        $this->assertSame([], $this->recordedDql, 'Nothing to write');

        $repository->setMissing([7, 9], true);
        $this->assertSame(['UPDATE App\BooksBundle\Entity\Book b SET b.missing = :missing WHERE b.id IN (:ids)'], $this->recordedDql);
        $this->assertSame([], $this->compile($this->recordedDql[0])['deprecations']);
    }

    public function testWhatTellsTheFileOfABookCompiles(): void
    {
        $library = $this->library();

        $this->assertSame([], new BookRepository($this->searchRegistry())->getRelinkKeys($library));

        $this->assertSame(['SELECT b.id, b.url, bm.title, bm.identifier FROM App\BooksBundle\Entity\Book b LEFT JOIN b.bookMetadata bm WHERE b.library = :library'], $this->recordedDql);
        $this->assertSame(['library' => $library], $this->recordedParameters[0]);
        $this->assertSame([], $this->compile($this->recordedDql[0])['deprecations']);
    }

    public function testTheBookOfAFileIsNotTheOneOfAnotherFolder(): void
    {
        $library = $this->library();
        // MySQL finds both for each of them: the collation of the column ignores letter case and accents
        $books = [new Book()->setUrl('/Café/Vol 1.epub'), new Book()->setUrl('/Cafe/Vol 1.epub')];
        $repository = self::getStubBuilder(BookRepository::class)->disableOriginalConstructor()->onlyMethods(['findBy'])->getStub();
        $repository->method('findBy')->willReturn($books);

        $this->assertSame($books[1], $repository->findByPath($library, '/Cafe/Vol 1.epub'));
        $this->assertNull($repository->findByPath($library, '/cafe/Vol 1.epub'));
    }

    public function testTheShelfStatisticsCompile(): void
    {
        $library = $this->library();
        $user = $this->user();
        $repository = new BookRepository($this->searchRegistry());

        $this->assertSame([], $repository->shelfStatistics($library, $user));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertStringStartsWith('SELECT IDENTITY(b.shelf) AS shelfId, b.id, b.url, b.created, bm.title, bm.cover, bm.coverVersion, b.missing, bp.fraction, bp.lastRead FROM', $dql);
        $this->assertStringContainsString('LEFT JOIN b.bookProgresses bp WITH bp.user = :user', $dql);
        $this->assertStringNotContainsString('bp.user', $this->whereOf($dql));
        $this->assertStringEndsWith('ORDER BY b.url ASC', $dql);
        $this->assertSame(['library' => $library, 'user' => $user], $this->recordedParameters[0]);
        $this->assertParametersMatchPlaceholders($dql, $this->recordedParameters[0]);

        $compiled = $this->compileDql($dql);
        $this->assertSame([], $compiled['deprecations']);
        $this->assertUserIsInTheJoinOnly($compiled['sql']);
    }
}
