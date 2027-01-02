<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiShelvesController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Model\Api\ShelfEditInput;
use App\BooksBundle\Model\Api\ShelfFolderInput;
use App\BooksBundle\Model\Api\ShelfInput;
use App\BooksBundle\Model\Api\ShelfPreviewQuery;
use App\BooksBundle\Model\Api\ShelfSourcesInput;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\NextBookFinder;
use App\BooksBundle\Service\Release\NewVolumeFinder;
use App\BooksBundle\Service\Release\RanobeDbClient;
use App\BooksBundle\Service\Release\ReleaseCheckProgress;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\BooksBundle\Service\Release\ShelfSeriesSorter;
use App\BooksBundle\Service\ShelfCreator;
use App\BooksBundle\Service\ShelfSummaryBuilder;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use App\Tests\BooksBundle\Epub\EpubFixture;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The shelf routes (ApiShelvesController) on a temporary library, the actions called directly like the other
 * controller tests (a WebTestCase would need a database for #[ResolveEntityFromRoute] and #[MapEntity]):
 * - add: 400 for a path that could leave the library, 404 for a folder missing on disk, 409 when the folder or the
 *   name already has a shelf, each with its message in `detail`, and nothing saved then; on success the shelf is saved
 *   with the normalized path, the trimmed name and this library, with every book below its folder;
 * - preview: the same answers as add for the folder, and the books that would join (ShelfCreatorTest covers which ones,
 *   ApiShelvesPreviewTest the route over HTTP);
 * - edit: 409 when another shelf has the name, its own name is fine, a new one is locked; a new RanobeDB series is read at once, 422 when it
 *   does not exist, 502 for an error of RanobeDB, nothing saved then; an automatic match goes with the old series;
 * - check releases: books:releases:check queued on operations_async, once while it waits or runs;
 * - a sub-folder: its series and its sources, 404 for a folder without books, 422 and 502 as above;
 * - books: {shelf, groups, books_count} grouped by BookFolderGrouper, or a plain list without `withSubShelves` (the
 *   Mercure cookie is set by the page, see the CoreBundle Mercure README);
 * - the shelf alone, as with its books (ShelfViewTest);
 * - index: the summaries of ShelfSummaryBuilder.
 *
 * A shelf of another library is refused before the action runs (LibraryRoutesTest).
 *
 * With an empty container, AbstractController::json() falls back to json_encode(), which writes an entity (private
 * properties only) as {}: the structure, the groups and the counts are checked that way, and three tests put the
 * application serializer in the container to check what the browser really gets for a new shelf, the books and the
 * index.
 */
class ApiShelvesControllerTest extends KernelTestCase
{
    use ShelfSeriesTestTrait;

    private const int LIBRARY_ID = 3;

    private EpubFixture $fixture;
    private Library $library;

    /** @var array<string, Shelf> shelves ShelfRepository::findOneBy() finds, by "path:..." or "name:..." */
    private array $existing = [];

    /** @var list<array<string, mixed>> criteria of ShelfRepository::findOneBy() */
    private array $shelfLookups = [];

    /** @var list<array{Library, string}> arguments of BookRepository::getWithPath() */
    private array $pathLookups = [];

    /** @var list<Shelf> shelves given to BookRepository::findByShelf() */
    private array $shelfBookLookups = [];

    /** @var list<Book> books BookRepository::getWithPath() and findByShelf() return */
    private array $books = [];

    /** @var list<object> */
    private array $persisted = [];

    /** @var list<object> */
    private array $removed = [];

    private int $flushes = 0;

    private ?ArrayAdapter $cache = null;

    /** @var array<int, ShelfMetadata> by the id of the shelf */
    private array $metadata = [];

    /** @var list<array{?int, int|bool|null}> what the worker was asked to look for on MangaBaka */
    private array $matched = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('library/Overlord/Part 2/Vol 1.epub', 'book');
        $this->fixture->createFile('library/Root.epub', 'book');
        mkdir($this->fixture->path('library/Empty folder'));
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, self::LIBRARY_ID);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    private function controller(?Container $container = null): ApiShelvesController
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $entityManager->method('remove')->willReturnCallback(function (object $entity): void {
            $this->removed[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });
        $controller = new ApiShelvesController($entityManager, new ShelfCreator(
            $entityManager,
            new BookFileLocator(),
            $this->bookRepository(),
            $this->shelfRepository(),
            $this->coverUrlGenerator(),
        ));
        $controller->setLibrary($this->library);
        $controller->setContainer($container ?? new Container());

        return $controller;
    }

    private function coverUrlGenerator(): BookCoverUrlGenerator
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturn(true);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "https://books.test/media/cache/resolve/$filter/$path");

        return new BookCoverUrlGenerator($cacheManager);
    }

    private function shelfRepository(): ShelfRepository
    {
        $repository = $this->createStub(ShelfRepository::class);
        $repository->method('findOneBy')->willReturnCallback(function (array $criteria): ?Shelf {
            $this->shelfLookups[] = $criteria;
            $field = array_key_last($criteria);
            $key = $field . ':' . $criteria[$field];

            return $this->existing[$key] ?? null;
        });

        return $repository;
    }

    private function bookRepository(): BookRepository
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('getWithPath')->willReturnCallback(function (Library $library, string $path): array {
            $this->pathLookups[] = [$library, $path];

            return $this->books;
        });
        $repository->method('findByShelf')->willReturnCallback(function (Shelf $shelf): array {
            $this->shelfBookLookups[] = $shelf;

            return $this->books;
        });

        return $repository;
    }


    private function shelf(int $id, string $name, string $path): Shelf
    {
        $shelf = (new Shelf())->setName($name)->setPath($path)->setLibrary($this->library);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, $id);

        return $shelf;
    }

    private function book(int $id, string $url, ?string $title = null): Book
    {
        $book = (new Book())->setUrl($url)->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);
        (new \ReflectionProperty(Book::class, 'created'))->setValue($book, new \DateTimeImmutable('2026-01-02T03:04:05+00:00'));
        if ($title !== null) {
            $book->setBookMetadata((new BookMetadata())->setTitle($title));
        }

        return $book;
    }

    /**
     * @return array<mixed>
     */
    private static function decode(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame([], $this->persisted, 'Nothing is saved');
        $this->assertSame([], $this->removed, 'Nothing is removed');
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->matched, 'Nothing is queued');
    }

    /**
     * The refusals of ShelfCreator are answered, not thrown: without debug, the error page would put "Conflict" in
     * `detail` instead of the message.
     */
    private function assertRefused(int $status, string $detail, Response $response): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['title' => Response::$statusTexts[$status], 'status' => $status, 'detail' => $detail], self::decode($response));
        $this->assertNothingSaved();
    }

    private function add(string $path, string $name, ?Container $container = null): Response
    {
        return $this->controller($container)->apiShelvesAdd(new ShelfInput($path, $name), $this->shelfRefresher());
    }

    private function preview(string $path, ?Container $container = null): Response
    {
        return $this->controller($container)->apiShelvesPreview(new ShelfPreviewQuery($path));
    }

    /**
     * A container with the application serializer, for the JSON the browser really gets. The editor sessions are
     * not in a database here: book 12 is the one with unsaved editor changes.
     */
    private function serializerContainer(): Container
    {
        self::bootKernel();
        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findDirtyBookIds')->willReturn([12]);
        static::getContainer()->set(BookEditSessionRepository::class, $sessions);
        $container = new Container();
        $container->set('serializer', static::getContainer()->get('serializer'));

        return $container;
    }

    public function testAddsAShelfWithTheBooksOfItsFolder(): void
    {
        $this->books = [$this->book(11, '/Overlord/Vol 1.epub'), $this->book(12, '/Overlord/Part 2/Vol 1.epub')];

        $response = $this->add('Overlord//', "  Overlord \t");

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $this->persisted);
        $shelf = $this->persisted[0];
        $this->assertInstanceOf(Shelf::class, $shelf);
        $this->assertSame(1, $this->flushes);
        $this->assertSame('/Overlord', $shelf->getPath(), 'The path in the form of the book urls');
        $this->assertSame('Overlord', $shelf->getName(), 'The name trimmed');
        $this->assertSame($this->library, $shelf->getLibrary());
        $this->assertSame($this->books, array_values($shelf->getBooks()->toArray()));
        foreach ($this->books as $book) {
            $this->assertSame($shelf, $book->getShelf());
        }
        $this->assertSame([[$this->library, '/Overlord']], $this->pathLookups, 'The books below the folder, in this library');
        $this->assertSame([[self::LIBRARY_ID, $shelf->getId()]], $this->matched, 'Its series is looked for');
        $this->assertSame([['library' => $this->library, 'path' => '/Overlord'], ['library' => $this->library, 'name' => 'Overlord']], $this->shelfLookups, 'Both checks use the stored forms');
    }

    public function testTheNewShelfAsTheBrowserGetsIt(): void
    {
        $this->books = [$this->book(11, '/Overlord/Vol 1.epub')];

        $response = $this->add('/Overlord', 'Overlord', $this->serializerContainer());

        // Not flushed for real: no id, and no creation date, which the database sets and Doctrine does not read back
        $this->assertSame(['id' => null, 'path' => '/Overlord', 'name' => 'Overlord', 'missing' => false, 'ranobedb_manual' => false, 'ranobedb_id' => null, 'mangabaka_id' => null, 'original_url' => null, 'translation_group' => null, 'library_id' => self::LIBRARY_ID, 'books_count' => 1], self::decode($response));
    }

    public function testAnEmptyFolderMakesAShelfWithoutBooks(): void
    {
        $this->add('/Empty folder', 'Empty');

        $this->assertCount(1, $this->persisted);
        $this->assertSame('/Empty folder', $this->persisted[0]->getPath());
        $this->assertSame(0, $this->persisted[0]->getBooksCount());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traversals(): iterable
    {
        yield 'parent folder' => ['/../x'];
        yield 'parent folder in the middle' => ['/Overlord/../../x'];
        yield 'current folder' => ['/./Overlord'];
        yield 'backslash' => ['Overlord\\Part 2'];
        yield 'NUL byte' => ["/Overlord\0"];
        yield 'root only' => ['/'];
    }

    #[DataProvider('traversals')]
    public function testAPathThatCouldLeaveTheLibraryIsABadRequest(string $path): void
    {
        $this->assertRefused(Response::HTTP_BAD_REQUEST, 'Invalid shelf path.', $this->add($path, 'Name'));
        $this->assertRefused(Response::HTTP_BAD_REQUEST, 'Invalid shelf path.', $this->preview($path));
        $this->assertSame([], $this->shelfLookups);
        $this->assertSame([], $this->pathLookups);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingFolders(): iterable
    {
        yield 'missing folder' => ['/Missing'];
        yield 'a file' => ['/Root.epub'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function deeperFolders(): iterable
    {
        yield 'existing sub-folder' => ['/Overlord/Part 2'];
        yield 'missing sub-folder' => ['/Overlord/Part 9'];
        yield 'without the leading slash' => ['Overlord/Part 2'];
    }

    /**
     * New books join the shelf of their first-level folder ("Add books", "find new"): a shelf on a deeper folder
     * would never get them, and would take its books away from the shelf of the folder above.
     */
    #[DataProvider('deeperFolders')]
    public function testAShelfOnAFolderBelowTheRootIsABadRequest(string $path): void
    {
        $this->assertRefused(Response::HTTP_BAD_REQUEST, 'A shelf must be a folder at the root of the library.', $this->add($path, 'Name'));
        $this->assertRefused(Response::HTTP_BAD_REQUEST, 'A shelf must be a folder at the root of the library.', $this->preview($path));
        $this->assertSame([], $this->shelfLookups);
        $this->assertSame([], $this->pathLookups);
    }

    #[DataProvider('missingFolders')]
    public function testAFolderMissingOnDiskIsNotFound(string $path): void
    {
        $this->assertRefused(Response::HTTP_NOT_FOUND, 'This folder does not exist in the library.', $this->add($path, 'Name'));
        $this->assertRefused(Response::HTTP_NOT_FOUND, 'This folder does not exist in the library.', $this->preview($path));
        $this->assertSame([], $this->shelfLookups);
    }

    public function testAFolderThatAlreadyHasAShelfIsAConflict(): void
    {
        $this->existing['path:/Overlord'] = $this->shelf(5, 'Overlord', '/Overlord');

        $this->assertRefused(Response::HTTP_CONFLICT, 'This folder already has a shelf.', $this->add('/Overlord', 'Another name'));
        $this->assertRefused(Response::HTTP_CONFLICT, 'This folder already has a shelf.', $this->preview('/Overlord'));
        $this->assertSame([['library' => $this->library, 'path' => '/Overlord'], ['library' => $this->library, 'path' => '/Overlord']], $this->shelfLookups);
        $this->assertSame([], $this->pathLookups);
    }

    public function testALibraryWithoutItsFolderIsUnavailable(): void
    {
        $this->library->setBasePath($this->fixture->path('not mounted'));
        $detail = 'The folder of the library cannot be reached: its disk may not be mounted.';

        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, $detail, $this->add('/Overlord', 'Overlord'));
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, $detail, $this->preview('/Overlord'));
        $this->assertSame([], $this->shelfLookups);
        $this->assertDirectoryDoesNotExist($this->fixture->path('not mounted'));
    }

    public function testANameThatAnotherShelfHasIsAConflict(): void
    {
        $this->existing['name:Saga'] = $this->shelf(6, 'Saga', '/Saga');

        $this->assertRefused(Response::HTTP_CONFLICT, 'Another shelf already has this name.', $this->add('/Overlord', ' Saga '));
        $this->assertSame([['library' => $this->library, 'path' => '/Overlord'], ['library' => $this->library, 'name' => 'Saga']], $this->shelfLookups, 'The trimmed name is looked up');
        $this->assertSame([], $this->pathLookups);
    }

    private function edit(Shelf $shelf, string $name): Response
    {
        return $this->editSeries($shelf, $name, $shelf->getRanobedbId(), []);
    }

    /**
     * @param list<MockResponse> $answers of RanobeDB, in order: one request more fails the test
     */
    private function editSeries(Shelf $shelf, string $name, ?int $series, array $answers, bool $isChosen = false): Response
    {
        $client = new RanobeDbClient(new MockHttpClient($answers), new MockClock());

        return $this->controller()->apiShelvesEdit(new User(), $shelf, new ShelfEditInput($name, $series, $isChosen, ' https://example.org/saga ', '  '), new ShelfReleaseUpdater($client, $this->metadataRepository(), $this->createStub(EntityManagerInterface::class)), $this->metadataRepository(), $this->metadataUpdater(), $this->shelfRefresher(), $this->shelfView());
    }

    private function metadataUpdater(): ShelfMetadataUpdater
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $creator = new ShelfCreator($entityManager, new BookFileLocator(), $this->bookRepository(), $this->shelfRepository(), $this->coverUrlGenerator());

        return new ShelfMetadataUpdater($this->createStub(MangaBakaClient::class), $this->metadataRepository(), $creator, $this->createStub(CoverStore::class), $entityManager, new MockClock());
    }

    private function shelfRefresher(): ShelfMetadataRefresher
    {
        $refresher = $this->createStub(ShelfMetadataRefresher::class);
        $refresher->method('start')->willReturnCallback(function (Library $library, ?int $shelf): void {
            $this->matched[] = [$library->getId(), $shelf];
        });
        $refresher->method('startAgain')->willReturnCallback(function (Shelf $shelf): void {
            $this->assertGreaterThan(count($this->matched), $this->flushes, 'After it is saved');
            $this->matched[] = $shelf->getId();
        });

        return $refresher;
    }

    private function metadataRepository(): ShelfMetadataRepository
    {
        $repository = $this->createStub(ShelfMetadataRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?ShelfMetadata => $this->metadata[$id] ?? null);
        $repository->method('findOrNew')->willReturnCallback(fn (Shelf $shelf): ShelfMetadata => $this->metadata[$shelf->getId()] ??= new ShelfMetadata($shelf));
        $repository->method('findByShelves')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->metadata, array_flip($ids)));

        return $repository;
    }

    private function sorter(): ShelfSeriesSorter
    {
        return new ShelfSeriesSorter(new NewVolumeFinder(new MockClock('2026-12-26')));
    }

    private static function ranobeDbSeries(string ...$titles): MockResponse
    {
        return new MockResponse(json_encode(['books' => array_map(static fn (int $index, string $title): array => [
            'title' => $title, 'book_type' => 'main', 'sort_order' => $index + 1, 'c_release_dates' => ['en' => 20200101 + $index],
        ], array_keys($titles), $titles)], JSON_THROW_ON_ERROR));
    }

    public function testAnotherSeriesOfAShelfIsReadAtOnce(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        self::addSeries($shelf, 1, 'Another saga', ['Another saga, Vol. 1' => 20200101]);
        self::addSeries($shelf, 2, 'Another side story', relation: 'side story');
        self::addSeries($shelf, 4, 'Chosen', relation: null);

        $response = $this->editSeries($shelf, 'Overlord', 2405, [self::ranobeDbSeries('Overlord, Vol. 1')]);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(2405, $shelf->getRanobedbId());
        $this->assertSame([[2405, 'main', ['Overlord, Vol. 1']], [4, null, []]], self::seriesOf($shelf), 'The related one goes with the old one, the one of a sub-folder stays');
        $this->assertSame(1, $this->flushes);
    }

    public function testASeriesThatAnAdminChoosesGivesItsTitleAtOnce(): void
    {
        $shelf = $this->shelf(5, 'My folder', '/My folder');
        $answer = new MockResponse('{"series": {"lang": "en", "title": "Overlord", "books": []}}');

        $data = self::decode($this->editSeries($shelf, 'My folder', 2405, [$answer]));

        $this->assertSame(['Overlord', 2405, true], [$data['name'], $data['ranobedb_id'], $data['ranobedb_manual']]);
        $this->assertSame([5], $this->matched);

        $this->editSeries($shelf, 'My name', 1, [$answer]);
        $this->assertSame(['My name', ['title']], [$shelf->getName(), $this->metadata[5]->getLockedFields()], 'Not over a name in the same request');
    }

    public function testTheSameSeriesIsConfirmed(): void
    {
        $shelf = $this->shelf(5, 'Lord', '/Lord');
        self::addSeries($shelf, 2405, 'Overlord');
        self::addSeries($shelf, 2, 'A side story', relation: 'side story');
        $answer = new MockResponse('{"series": {"lang": "en", "title": "Overlord", "books": []}}');

        $this->editSeries($shelf, 'Lord', 2405, []);
        $this->assertSame([false, 'Lord', []], [$shelf->isRanobedbManual(), $shelf->getName(), $this->matched], 'Another field was edited');

        $this->editSeries($shelf, 'Lord', 2405, [$answer], true);
        $this->assertSame([true, 'Overlord', [5]], [$shelf->isRanobedbManual(), $shelf->getName(), $this->matched]);
        $this->assertSame([[2405, 'main', []], [2, 'side story', []]], self::seriesOf($shelf));

        $this->editSeries($shelf, 'Overlord', 2405, []);
        $this->assertSame([true, [5]], [$shelf->isRanobedbManual(), $this->matched], 'It stays');
    }

    public function testAnotherSeriesOfAShelfDropsItsAutomaticMatch(): void
    {
        $shelf = $this->shelf(5, 'Wrong saga', '/Overlord')->setRanobedbId(1)->setMangabakaId(7);
        $this->metadata[5] = new ShelfMetadata($shelf)->fill(new MetadataSeries(7, 'Wrong saga', year: 2006))->setMatch(false, new \DateTimeImmutable());

        $data = self::decode($this->editSeries($shelf, 'Wrong saga', 2405, [self::ranobeDbSeries('Overlord, Vol. 1')]));

        $this->assertSame([2405, null, 'Overlord'], [$shelf->getRanobedbId(), $shelf->getMangabakaId(), $shelf->getName()], 'The title of the wrong series goes too');
        $this->assertSame([null, null], [$this->metadata[5]->getYear(), $this->metadata[5]->getMatchTried()]);
        $this->assertSame(['Overlord', null], [$data['name'], $data['match']]);
        $this->assertSame([5], $this->matched, 'Looked for again, with the series an admin wrote');
    }

    public function testEmptyingTheSeriesDoesNotLookForTheTitleOfTheOldOne(): void
    {
        $shelf = $this->shelf(5, 'Wrong saga', '/Overlord')->setRanobedbId(1)->setMangabakaId(7);
        $this->metadata[5] = new ShelfMetadata($shelf)->setProviderTitle('Wrong saga');
        $search = new MockResponse('{"series": []}');

        $this->editSeries($shelf, 'Wrong saga', null, [$search]);

        $this->assertStringContainsString('q=Overlord&', $search->getRequestUrl());
    }

    public function testTheMatchOfAnAdminStaysWithAnotherSeries(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord')->setRanobedbId(1)->setMangabakaId(7);
        $this->metadata[5] = new ShelfMetadata($shelf)->setMatch(true, new \DateTimeImmutable());

        $this->editSeries($shelf, 'Overlord', 2405, [self::ranobeDbSeries('Overlord, Vol. 1')]);

        $this->assertSame([2405, 7], [$shelf->getRanobedbId(), $shelf->getMangabakaId()]);
        $this->assertSame([5], $this->matched, 'For the title of the new one');
    }

    public function testTheFirstSeriesOfAShelfKeepsItsMatch(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord')->setMangabakaId(7);

        $this->editSeries($shelf, 'Overlord', 2405, [self::ranobeDbSeries('Overlord, Vol. 1')]);

        $this->assertSame([2405, 7, [5]], [$shelf->getRanobedbId(), $shelf->getMangabakaId(), $this->matched]);
    }

    public function testEmptyingTheSeriesOfAShelfFindsItByName(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord')->setRanobedbId(1);

        $response = $this->editSeries($shelf, 'Overlord', null, [
            new MockResponse('{"series": [{"id": 2405, "title": "Overlord"}]}'),
            self::ranobeDbSeries('Overlord, Vol. 1'),
        ]);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame([2405, false], [$shelf->getRanobedbId(), $shelf->isRanobedbManual()], 'Nobody says that it is the right one');
        $this->assertSame([5], $this->matched);
    }

    public function testEmptyingTheSeriesOfAShelfWithoutOneByItsNameIsFine(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        self::addSeries($shelf, 1, 'Other', ['Other, Vol. 1' => 20200101]);

        $response = $this->editSeries($shelf, 'Overlord', null, [new MockResponse('{"series": []}')]);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertNull($shelf->getRanobedbId());
        $this->assertSame([], $shelf->getSeries(), 'The old series is gone');
        $this->assertSame(1, $this->flushes);
    }

    public function testAnUnknownSeriesIsNotSaved(): void
    {
        $response = $this->editSeries($this->shelf(5, 'Overlord', '/Overlord'), 'Overlord', 7, [new MockResponse('', ['http_code' => 404])]);

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'RanobeDB has no series with this id.', $response);
    }

    #[DataProvider('ranobeDbErrors')]
    public function testAnErrorOfRanobeDbSavesNothing(array $info): void
    {
        $response = $this->editSeries($this->shelf(5, 'Overlord', '/Overlord'), 'Overlord', 7, [new MockResponse('', $info)]);

        $this->assertRefused(Response::HTTP_BAD_GATEWAY, 'RanobeDB does not answer: try again later.', $response);
    }

    public static function ranobeDbErrors(): iterable
    {
        yield 'an error' => [['http_code' => 500]];
        yield 'not reachable' => [['error' => 'Host unreachable']];
    }

    private function editPart(Shelf $shelf, string $folder, ?int $series, MockResponse ...$answers): Response
    {
        $client = new RanobeDbClient(new MockHttpClient($answers), new MockClock());

        return $this->controller()->apiShelvesPartEdit($shelf, new ShelfFolderInput($folder), new ShelfSourcesInput($series, ' https://example.org/side ', ' Some group '), new ShelfReleaseUpdater($client, $this->metadataRepository(), $this->createStub(EntityManagerInterface::class)), $this->shelfView());
    }

    public function testAnAdminChangesASubFolder(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        self::addSeries($shelf, 2405, 'Overlord', ['Overlord, Vol. 1' => 20160524]);
        $this->overlordBooks();

        $data = self::decode($this->editPart($shelf, 'Part 2', 9, self::ranobeDbSeries('Tale, Vol. 1', 'Tale, Vol. 2')));

        $this->assertSame(['name' => 'Part 2', 'folder' => '/Overlord/Part 2'], array_diff_key($data, ['part' => true]), 'Without its books');
        $this->assertSame([9, true, 1, 2, 'https://example.org/side', 'Some group'], [$data['part']['ranobedb']['id'], $data['part']['ranobedb']['manual'], $data['part']['owned'], $data['part']['total'], $data['part']['original_url'], $data['part']['translation_group']]);
        $this->assertSame([[2405, 9], 1], [array_column(self::seriesOf($shelf), 0), $this->flushes]);
        $this->assertSame($data['part'], self::decode($this->shelfBooks($shelf))['groups'][1]['part'], 'As with the books');

        $this->editPart($shelf, 'Part 2', 9);
        $this->assertSame(9, $shelf->findPart('Part 2')?->getRanobedbId(), 'The same one is not read again');

        $data = self::decode($this->editPart($shelf, 'Part 2', null));
        $this->assertSame([null, [2405]], [$data['part']['ranobedb'], array_column(self::seriesOf($shelf), 0)], 'The titles of its books say nothing');
    }

    public function testWhatCannotBeSavedOfASubFolder(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        $this->overlordBooks();

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'RanobeDB has no series with this id.', $this->editPart($shelf, 'Part 2', 9, new MockResponse('', ['http_code' => 404])));
        $this->assertRefused(Response::HTTP_BAD_GATEWAY, 'RanobeDB does not answer: try again later.', $this->editPart($shelf, 'Part 2', 9, new MockResponse('', ['http_code' => 500])));

        // The second one is the section of the books right in the shelf
        foreach (['Part 3', 'Overlord', 'part 2'] as $folder) {
            try {
                $this->editPart($shelf, $folder, 9);
                $this->fail("$folder has no section of its own.");
            } catch (MetadataException $e) {
                $this->assertSame([Response::HTTP_NOT_FOUND, 'No book of the shelf is in this folder.'], [$e->getStatusCode(), $e->getMessage()]);
            }
        }
        $this->assertSame([[], 0], [$shelf->getParts(), $this->flushes]);
    }

    private function checkProgress(): ReleaseCheckProgress
    {
        return new ReleaseCheckProgress($this->cache ??= new ArrayAdapter());
    }

    public function testACheckForNewVolumesIsQueuedOnceOnTheSharedWorker(): void
    {
        $sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps) use (&$sent): Envelope {
            return $sent[] = new Envelope($message, $stamps);
        });

        $first = $this->controller()->apiShelvesCheckReleases($this->checkProgress(), $bus);
        $second = $this->controller()->apiShelvesCheckReleases($this->checkProgress(), $bus);

        $this->assertSame(Response::HTTP_ACCEPTED, $first->getStatusCode());
        $this->assertSame('queued', self::decode($first)['status']);
        $this->assertSame(self::decode($first), self::decode($second), 'The one already waiting');
        $this->assertCount(1, $sent);
        $this->assertEquals(new RunCommandMessage('books:releases:check --library=3', throwOnFailure: false), $sent[0]->getMessage());
        $this->assertSame(['operations_async'], $sent[0]->last(TransportNamesStamp::class)?->getTransportNames());
    }

    public function testTheNewAndUpcomingVolumesOfAShelf(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        self::addSeries($shelf, 2405, 'Overlord', ['Overlord, Vol. 1' => 20160524, 'Overlord, Vol. 99' => 20260699, 'Overlord, Vol. 100' => 20270112]);
        $this->books = [$this->book(11, '/Overlord/Overlord - LN 01.epub')];

        $data = self::decode($this->shelfBooks($shelf))['shelf'];

        $this->assertSame(2405, $data['ranobedb_id']);
        $this->assertSame([['title' => 'Overlord, Vol. 99', 'date' => '2026-06', 'url' => 'https://ranobedb.org/series/2405']], $data['new_volumes']);
        $this->assertSame([['title' => 'Overlord, Vol. 100', 'date' => '2027-01-12', 'url' => 'https://ranobedb.org/series/2405']], $data['upcoming_volumes']);
    }

    public function testRenamesAShelf(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');

        $response = $this->edit($shelf, '  The Overlord  ');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('The Overlord', $shelf->getName());
        $this->assertTrue($this->metadata[5]->isLocked('title'), 'No refresh of the metadata changes it');
        $this->assertSame(['https://example.org/saga', null], [$shelf->getOriginalUrl(), $shelf->getTranslationGroup()]);
        $this->assertSame([5, 'The Overlord', 'https://example.org/saga', ['title']], [self::decode($response)['id'], self::decode($response)['name'], self::decode($response)['original_url'], self::decode($response)['metadata']['locked']]);
        $this->assertSame('/Overlord', $shelf->getPath(), 'The folder never changes');
        $this->assertSame(1, $this->flushes);
        $this->assertSame([['library' => $this->library, 'name' => 'The Overlord']], $this->shelfLookups);
    }

    public function testRenamingAShelfToItsOwnNameIsFine(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        $this->existing['name:Overlord'] = $shelf;

        $response = $this->edit($shelf, 'Overlord ');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('Overlord', $shelf->getName());
        $this->assertSame([], $this->metadata, 'Nothing is locked');
        $this->assertSame(1, $this->flushes);
        $this->assertSame([['library' => $this->library, 'name' => 'Overlord']], $this->shelfLookups);
    }

    public function testRenamingAShelfToTheNameOfAnotherIsAConflict(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        $this->existing['name:Saga'] = $this->shelf(6, 'Saga', '/Saga');

        $this->assertRefused(Response::HTTP_CONFLICT, 'Another shelf already has this name.', $this->edit($shelf, ' Saga'));
        $this->assertSame('Overlord', $shelf->getName(), 'The name does not change');
    }

    private function shelfBooks(Shelf $shelf, string $query = '', ?Container $container = null): Response
    {
        $request = Request::create('https://books.test/api/libraries/3/shelves/' . $shelf->getId() . '/books' . $query);

        return $this->controller($container)->apiShelvesIdBooks($request, new User(), $shelf, $this->bookRepository(), $this->shelfView());
    }

    private function shelfView(): ShelfView
    {
        return new ShelfView(
            $this->bookRepository(),
            $this->createStub(BookProgressRepository::class),
            $this->metadataRepository(),
            new NextBookFinder($this->bookRepository(), new BookFolderGrouper()),
            new BookFolderGrouper(),
            $this->sorter(),
            $this->coverUrlGenerator(),
        );
    }

    /**
     * The books of a shelf as BookRepository::findByShelf() gives them, by path
     */
    private function overlordBooks(): void
    {
        $this->books = [
            $this->book(11, '/Overlord/Overlord 01.epub'),
            $this->book(13, '/Overlord/Part 10/Vol 1.epub', 'Part ten'),
            $this->book(12, '/Overlord/Part 2/Vol 1.epub', 'Part two'),
            $this->book(14, '/Overlord/Part 2/Side/Extra.epub'),
        ];
    }

    public function testTheBooksOfAShelfGroupedByFolder(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord')->setMissing(true);
        $this->overlordBooks();

        $data = self::decode($this->shelfBooks($shelf));

        $this->assertSame(['shelf', 'groups', 'books_count'], array_keys($data));
        $this->assertSame(['id' => 5, 'name' => 'Overlord', 'path' => '/Overlord', 'missing' => true], array_slice($data['shelf'], 0, 4), 'ShelfViewTest has the rest');
        $this->assertSame(4, $data['books_count']);
        // json_encode() writes each Book as {}: the groups are checked by their names, folders and sizes
        $this->assertSame([
            ['name' => 'Overlord', 'folder' => '/Overlord', 'books' => 1],
            ['name' => 'Part 2', 'folder' => '/Overlord/Part 2', 'books' => 2],
            ['name' => 'Part 10', 'folder' => '/Overlord/Part 10', 'books' => 1],
        ], array_map(static fn (array $group): array => ['name' => $group['name'], 'folder' => $group['folder'], 'books' => count($group['books'])], $data['groups']));
        $this->assertSame([false, true, true], array_map(static fn (array $group): bool => isset($group['part']), $data['groups']), 'ShelfViewTest has what is in it');
        $this->assertSame([$shelf], $this->shelfBookLookups, 'Read once, also for the shelf');
    }

    public function testAShelfAlone(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        $this->overlordBooks();
        $books = self::decode($this->shelfBooks($shelf, '', $this->serializerContainer()));

        $data = self::decode($this->controller($this->serializerContainer())->apiShelvesId(new User(), $shelf, $this->shelfView()));

        $this->assertSame($books['shelf'], $data, 'As with its books');
    }

    public function testTheBooksOfAShelfAsTheBrowserGetsThem(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        $this->overlordBooks();
        $data = self::decode($this->shelfBooks($shelf, '', $this->serializerContainer()));

        $this->assertSame(['shelf', 'groups', 'books_count'], array_keys($data));
        $this->assertSame([
            ['Overlord', '/Overlord', [[11, '/Overlord/Overlord 01.epub', null]]],
            ['Part 2', '/Overlord/Part 2', [[12, '/Overlord/Part 2/Vol 1.epub', 'Part two'], [14, '/Overlord/Part 2/Side/Extra.epub', null]]],
            ['Part 10', '/Overlord/Part 10', [[13, '/Overlord/Part 10/Vol 1.epub', 'Part ten']]],
        ], array_map(static fn (array $group): array => [
            $group['name'],
            $group['folder'],
            array_map(static fn (array $book): array => [$book['id'], $book['url'], $book['book_metadata']['title'] ?? null], $group['books']),
        ], $data['groups']));
        $book = $data['groups'][1]['books'][0];
        $this->assertSame(self::LIBRARY_ID, $book['library_id']);
        $this->assertTrue($book['edit_dirty'], 'open in the editor with unsaved changes');
        $this->assertFalse($data['groups'][0]['books'][0]['edit_dirty']);
        $this->assertArrayHasKey('cover_url', $book['book_metadata'], 'The thumbnail filter of the list is applied');
        $this->assertNull($book['book_metadata']['cover_url']);
    }

    public function testTheBooksOfAShelfWithoutSubShelvesAreAPlainList(): void
    {
        $shelf = $this->shelf(5, 'Overlord', '/Overlord');
        $this->overlordBooks();

        $data = self::decode($this->shelfBooks($shelf, '?withSubShelves=0'));

        $this->assertTrue(array_is_list($data));
        $this->assertCount(4, $data);
    }

    public function testTheIndexOfTheShelves(): void
    {
        $shelves = $this->createMock(ShelfRepository::class);
        $shelves->expects($this->once())->method('findWithSeries')->with($this->library)->willReturn([$this->shelf(6, 'Alpha', '/Alpha')->setMissing(true), $this->shelf(5, 'Overlord', '/Overlord')]);
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        $statisticsLookups = [];
        $bookRepository = $this->createStub(BookRepository::class);
        $bookRepository->method('shelfStatistics')->willReturnCallback(static function (Library $library, User $forUser) use (&$statisticsLookups): array {
            $statisticsLookups[] = [$library, $forUser];

            return [
                ['shelfId' => 5, 'id' => 12, 'url' => '/Overlord/Part 1/Vol 1.epub', 'created' => new \DateTimeImmutable('2026-03-01T00:00:00+00:00'), 'title' => null, 'cover' => true, 'coverVersion' => 'abc', 'missing' => true, 'fraction' => 0.5, 'lastRead' => new \DateTimeImmutable('2026-05-01T10:00:00+00:00')],
                ['shelfId' => null, 'id' => 31, 'url' => '/Alone.epub', 'created' => new \DateTimeImmutable('2026-07-01T00:00:00+00:00'), 'title' => null, 'cover' => false, 'coverVersion' => null, 'missing' => false, 'fraction' => null, 'lastRead' => null],
            ];
        });
        $this->metadata[5] = new ShelfMetadata($this->shelf(5, 'Overlord', '/Overlord'))->fill(new MetadataSeries(7, 'Overlord', status: MetadataStatus::Releasing, contentRating: ContentRating::Safe, licensed: true, authors: ['Aki Author'], genres: ['Comedy', 'Drama']));
        $response = $this->controller($this->serializerContainer())->apiShelves($user, $bookRepository, $shelves, $this->metadataRepository(), new ShelfSummaryBuilder($this->coverUrlGenerator(), $this->sorter()));

        $this->assertSame([
            'shelves' => [
                ['id' => 6, 'name' => 'Alpha', 'path' => '/Alpha', 'books_count' => 0, 'read_count' => 0, 'reading_count' => 0, 'folders_count' => 0, 'last_read' => null, 'last_added' => null, 'cover_book_id' => null, 'cover_url' => null, 'new_volumes' => [], 'skipped_volumes' => [], 'authors' => [], 'genres' => [], 'status' => null, 'content_rating' => null, 'licensed' => null, 'missing' => true, 'missing_count' => 0],
                ['id' => 5, 'name' => 'Overlord', 'path' => '/Overlord', 'books_count' => 1, 'read_count' => 0, 'reading_count' => 1, 'folders_count' => 1, 'last_read' => '2026-05-01T10:00:00+00:00', 'last_added' => '2026-03-01T00:00:00+00:00', 'cover_book_id' => 12, 'cover_url' => 'https://books.test/media/cache/resolve/books_thumb/12?v=abc', 'new_volumes' => [], 'skipped_volumes' => [], 'authors' => ['Aki Author'], 'genres' => ['Comedy', 'Drama'], 'status' => 'releasing', 'content_rating' => 'safe', 'licensed' => true, 'missing' => false, 'missing_count' => 1],
            ],
            'not_in_shelves' => ['id' => null, 'name' => null, 'path' => null, 'books_count' => 1, 'read_count' => 0, 'reading_count' => 0, 'folders_count' => 0, 'last_read' => null, 'last_added' => '2026-07-01T00:00:00+00:00', 'cover_book_id' => null, 'cover_url' => null, 'new_volumes' => [], 'skipped_volumes' => [], 'authors' => [], 'genres' => [], 'status' => null, 'content_rating' => null, 'licensed' => null, 'missing' => false, 'missing_count' => 0],
            'upcoming_volumes' => [],
        ], self::decode($response));
        $this->assertSame([[$this->library, $user]], $statisticsLookups, 'The statistics of this library for the current user');
    }
}
