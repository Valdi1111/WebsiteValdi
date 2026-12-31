<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\Api\BookAddInput;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\CoreBundle\Entity\User;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\Validation;

/**
 * POST /api/libraries/{library}/books ("Add book"), "Recreate" and the two routes that serve the file, on a temporary
 * library with the real locator, extractor and metadata updater:
 * - add: 400 for a path that could leave the library, 404 for a missing file, 503 when the library folder cannot be
 *   reached, 409 for a file already registered, 422 for a file that is not a readable EPUB, and nothing is saved in any
 *   of those cases; on success the Book is
 *   persisted with the metadata read from the file, on the shelf of its first folder looked up in this library;
 * - recreate: reads the file again and drops the thumbnails; a book of another library is "not found";
 * - delete: drops the thumbnails of the book, and not the ones of the manga with the same id;
 * - the file routes: confined to the library, 404 for a book of another library;
 * - BookAddInput: only non-empty .epub paths pass the validation.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database
 * (#[ResolveEntityFromRoute], #[MapEntity], the user provider).
 */
class ApiBooksAddControllerTest extends TestCase
{
    private const int LIBRARY_ID = 3;

    private EpubFixture $fixture;
    private Library $library;
    private User $user;

    /** @var list<object> */
    private array $persisted = [];

    private int $flushes = 0;

    /** @var list<array{Book, string}> */
    private array $published = [];

    /** @var list<Book> the books whose covers the worker was asked for */
    private array $covers = [];

    /** @var list<array<string, mixed>> criteria of BookRepository::findOneBy() */
    private array $bookLookups = [];

    /** @var list<array<string, mixed>> criteria of ShelfRepository::findOneBy() */
    private array $shelfLookups = [];

    /** @var list<mixed> paths given to CacheManager::remove() */
    private array $removedThumbnails = [];

    private ?Book $registered = null;
    private ?Shelf $shelf = null;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('outside/Secret.epub', 'outside');
        mkdir($this->fixture->path('library'));
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, self::LIBRARY_ID);
        $this->user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->user, 1);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function writeEpub(string $name, string $title = 'The Main Title'): void
    {
        $this->fixture->create(EpubFixture::opf(
            <<<XML
                <dc:identifier id="pub-id">urn:uuid:1234</dc:identifier>
                <dc:title>{$title}</dc:title>
                <dc:creator opf:role="aut">Aki Author</dc:creator>
                <dc:creator opf:role="ill">Ito Illustrator</dc:creator>
                <dc:language>en</dc:language>
                <dc:date opf:event="publication">2019-02-21</dc:date>
                <meta name="calibre:series" content="The Calibre Saga"/>
                <meta name="calibre:series_index" content="2.0"/>
                <meta name="cover" content="img1"/>
                XML,
            '<item id="img1" href="Images/front.png" media-type="image/png"/>',
            version: '2.0',
            attributes: 'unique-identifier="pub-id"',
        ), ['OEBPS/Images/front.png' => EpubFixture::PNG], 'library/' . $name);
    }

    private function controller(): ApiBooksController
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
            // The database gives a new book its id
            foreach ($this->persisted as $entity) {
                if ($entity instanceof Book && $entity->getId() === null) {
                    (new \ReflectionProperty(Book::class, 'id'))->setValue($entity, 42);
                }
            }
        });
        $controller = new ApiBooksController($entityManager, new BookFileLocator());
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }

    private function updater(): BookMetadataUpdater
    {
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (mixed $paths = null): void {
            $this->removedThumbnails[] = $paths;
        });

        return new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $cacheManager);
    }

    private function publisher(): BookUpdatePublisher
    {
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            $this->published[] = [$book, $action];
        });

        return $publisher;
    }

    private function warmup(): CoverWarmup
    {
        $warmup = $this->createStub(CoverWarmup::class);
        $warmup->method('start')->willReturnCallback(function (Book ...$books): void {
            $this->assertNotSame(0, $this->flushes, 'The worker reads the database');
            array_push($this->covers, ...$books);
        });

        return $warmup;
    }

    private function add(string $url): Response
    {
        $bookRepository = $this->createStub(BookRepository::class);
        $bookRepository->method('findOneBy')->willReturnCallback(function (array $criteria): ?Book {
            $this->bookLookups[] = $criteria;

            return $this->registered;
        });
        $shelfRepository = $this->createStub(ShelfRepository::class);
        $shelfRepository->method('findOneBy')->willReturnCallback(function (array $criteria): ?Shelf {
            $this->shelfLookups[] = $criteria;

            return $this->shelf;
        });

        return $this->controller()->apiBooksAdd(new BookAddInput($url), $this->user, $bookRepository, $shelfRepository, $this->updater(), $this->publisher(), $this->warmup());
    }

    /**
     * Status and message of an action that fails: thrown as an HTTP exception, or answered when the file is not there
     * (thrown, its message would not reach the user without debug).
     *
     * @param callable(): Response $action
     *
     * @return array{int, string}
     */
    private function failureOf(callable $action): array
    {
        try {
            $response = $action();
        } catch (HttpExceptionInterface $e) {
            return [$e->getStatusCode(), $e->getMessage()];
        }
        $this->assertContains($response->getStatusCode(), [Response::HTTP_NOT_FOUND, Response::HTTP_SERVICE_UNAVAILABLE], 'The action must fail');
        $problem = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($response->getStatusCode(), $problem['status']);
        $this->assertStringNotContainsString($this->fixture->getDir(), $problem['detail'], 'The folders of the server are not shown');

        return [$response->getStatusCode(), $problem['detail']];
    }

    private function assertAddFails(int $status, string $url): string
    {
        [$actual, $message] = $this->failureOf(fn (): Response => $this->add($url));
        $this->assertSame($status, $actual, $message);
        $this->assertSame([], $this->persisted, 'Nothing is saved');
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published, 'Nothing is announced');

        return $message;
    }

    private function registeredBook(string $url, ?Library $library = null): Book
    {
        $book = (new Book())->setUrl($url)->setLibrary($library ?? $this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);

        return $book;
    }

    private function otherLibrary(): Library
    {
        $library = (new Library())->setName('Other library')->setBasePath($this->fixture->path('outside'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, self::LIBRARY_ID + 1);

        return $library;
    }

    public function testAddsABookWithTheMetadataOfItsFile(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');
        $this->shelf = (new Shelf())->setPath('/Saga')->setLibrary($this->library);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($this->shelf, 5);

        $response = $this->add('/Saga/Vol 2.epub');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['id' => 42, 'shelf_id' => 5], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));

        $this->assertCount(1, $this->persisted);
        $book = $this->persisted[0];
        $this->assertInstanceOf(Book::class, $book);
        $this->assertSame(1, $this->flushes);
        $this->assertSame('/Saga/Vol 2.epub', $book->getUrl());
        $this->assertSame($this->library, $book->getLibrary());
        $this->assertSame($this->shelf, $book->getShelf());

        $metadata = $book->getBookMetadata();
        $this->assertInstanceOf(BookMetadata::class, $metadata);
        $this->assertSame($book, $metadata->getBook());
        $this->assertSame('urn:uuid:1234', $metadata->getIdentifier());
        $this->assertSame('The Main Title', $metadata->getTitle());
        $this->assertSame('Aki Author', $metadata->getCreator());
        $this->assertSame(['Aki Author', 'Ito Illustrator'], array_column($metadata->getCreators() ?? [], 'name'));
        $this->assertSame('en', $metadata->getLanguage());
        $this->assertSame('2019-02-21', $metadata->getPublication()?->format('Y-m-d'));
        $this->assertSame('The Calibre Saga', $metadata->getSeries());
        $this->assertSame('2.00', $metadata->getSeriesIndex());
        $this->assertTrue($metadata->hasCover());
        $this->assertSame('OEBPS/Images/front.png', $metadata->getCoverPath());
        $this->assertSame(sprintf('%08x', crc32(EpubFixture::PNG)), $metadata->getCoverVersion());

        $this->assertCount(1, $book->getBookProgresses(), 'The progress of the user who added it');
        $this->assertSame($this->user, $book->getBookProgresses()->first()->getUser());

        $this->assertSame([['library' => $this->library, 'url' => '/Saga/Vol 2.epub']], $this->bookLookups, 'The duplicate check is scoped to the library');
        $this->assertSame([['library' => $this->library, 'path' => '/Saga']], $this->shelfLookups, 'The shelf of the first folder, of this library');
        $this->assertSame([[$book, BookUpdatePublisher::ADD]], $this->published);
        $this->assertSame([$book], $this->covers);
        $this->assertSame([], $this->removedThumbnails, 'A new book has no thumbnails to remove');
    }

    public function testABookAtTheRootOfTheLibraryHasNoShelf(): void
    {
        $this->writeEpub('Alone.epub');

        $response = $this->add('/Alone.epub');

        $this->assertSame(['id' => 42, 'shelf_id' => null], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame([], $this->shelfLookups);
        $this->assertNull($this->persisted[0]->getShelf());
    }

    public function testAFolderWithoutShelfLeavesTheBookOutOfShelves(): void
    {
        $this->writeEpub('Saga/Arc 1/Vol 2.epub');

        $response = $this->add('/Saga/Arc 1/Vol 2.epub');

        $this->assertSame(['id' => 42, 'shelf_id' => null], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame([['library' => $this->library, 'path' => '/Saga']], $this->shelfLookups, 'Only the first folder names the shelf');
    }

    public function testTheShelfOfAFolderThatOnlyLooksTheSameIsNotTaken(): void
    {
        $this->writeEpub('Cafe/Vol 1.epub');
        // MySQL finds it for "/Cafe": the collation of the column ignores accents and letter case
        $this->shelf = (new Shelf())->setPath('/Café')->setLibrary($this->library);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($this->shelf, 5);

        $response = $this->add('/Cafe/Vol 1.epub');

        $this->assertSame(['id' => 42, 'shelf_id' => null], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testALibraryWithoutItsFolderIsUnavailable(): void
    {
        $this->library->setBasePath($this->fixture->path('not mounted'));

        $response = $this->add('/Saga/Vol 2.epub');

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        $this->assertSame([], $this->persisted);
        $this->assertDirectoryDoesNotExist($this->fixture->path('not mounted'));
    }

    public function testThePathIsStoredNormalized(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');

        $this->add('Saga//Vol 2.epub');

        $this->assertSame('/Saga/Vol 2.epub', $this->persisted[0]->getUrl());
        $this->assertSame('/Saga/Vol 2.epub', $this->bookLookups[0]['url'], 'The duplicate check uses the stored form');
    }

    public function testANameWithDotsIsAccepted(): void
    {
        $this->writeEpub('I see.. Dragon summoning.epub');

        $this->add('/I see.. Dragon summoning.epub');

        $this->assertSame('/I see.. Dragon summoning.epub', $this->persisted[0]->getUrl());
    }

    public function testAFileAlreadyRegisteredIsAConflict(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');
        $this->registered = $this->registeredBook('/Saga/Vol 2.epub');

        $this->assertAddFails(Response::HTTP_CONFLICT, '/Saga/Vol 2.epub');
        $this->assertSame([['library' => $this->library, 'url' => '/Saga/Vol 2.epub']], $this->bookLookups);
    }

    public function testAMissingFileIsNotFound(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');

        $this->assertStringContainsString('no longer in the library', $this->assertAddFails(Response::HTTP_NOT_FOUND, '/Saga/Vol 9.epub'));
        $this->assertSame([], $this->bookLookups);
    }

    public function testALibraryThatCannotBeReachedIsUnavailable(): void
    {
        // An empty folder: the mount point of a disk that is not mounted
        $this->assertStringContainsString('may not be mounted', $this->assertAddFails(Response::HTTP_SERVICE_UNAVAILABLE, '/Saga/Vol 2.epub'));

        $this->library->setBasePath($this->fixture->path('gone'));
        $this->assertAddFails(Response::HTTP_SERVICE_UNAVAILABLE, '/Saga/Vol 2.epub');
        $this->assertSame([], $this->bookLookups);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traversals(): iterable
    {
        yield 'parent folder' => ['/../outside/Secret.epub'];
        yield 'parent folder in the middle' => ['/Saga/../../outside/Secret.epub'];
        yield 'relative parent folder' => ['../outside/Secret.epub'];
        yield 'backslashes' => ['..\\outside\\Secret.epub'];
        yield 'current folder' => ['/./Saga/Vol 2.epub'];
        yield 'NUL byte' => ["/Saga/Vol 2.epub\0.epub"];
    }

    #[DataProvider('traversals')]
    public function testATraversalIsABadRequest(string $url): void
    {
        $this->writeEpub('Saga/Vol 2.epub');

        $this->assertAddFails(Response::HTTP_BAD_REQUEST, $url);
        $this->assertSame([], $this->bookLookups);
    }

    public function testALinkLeadingOutsideTheLibraryIsABadRequest(): void
    {
        $this->writeEpub('../outside/Real.epub');
        if (!function_exists('symlink') || !@symlink($this->fixture->path('outside/Real.epub'), $this->fixture->path('library/Linked.epub'))) {
            $this->markTestSkipped('Symbolic links are not supported here.');
        }

        $this->assertAddFails(Response::HTTP_BAD_REQUEST, '/Linked.epub');
    }

    public function testAFileThatIsNotAnEpubIsUnprocessable(): void
    {
        $this->fixture->createFile('library/Saga/Fake.epub', 'This is plain text, not a zip archive.');

        $message = $this->assertAddFails(Response::HTTP_UNPROCESSABLE_ENTITY, '/Saga/Fake.epub');
        $this->assertStringContainsString('not a readable EPUB', $message);
    }

    public function testAZipWithoutContainerIsUnprocessable(): void
    {
        $this->fixture->create(EpubFixture::opf('<dc:title>No Container</dc:title>'), name: 'library/NoContainer.epub', container: false);

        $this->assertAddFails(Response::HTTP_UNPROCESSABLE_ENTITY, '/NoContainer.epub');
    }

    public function testAnEpubWithABrokenPackageDocumentIsUnprocessable(): void
    {
        $this->fixture->create('<package><metadata>', name: 'library/Broken.epub');

        $this->assertAddFails(Response::HTTP_UNPROCESSABLE_ENTITY, '/Broken.epub');
    }

    public function testRecreateReadsTheFileAgain(): void
    {
        $this->writeEpub('Saga/Vol 2.epub', 'A New Title');
        $book = $this->registeredBook('/Saga/Vol 2.epub');
        $book->setBookMetadata((new BookMetadata())->setTitle('An Old Title')->setCoverEntry('OEBPS/Images/front.png', sprintf('%08x', crc32(EpubFixture::PNG))));

        $response = $this->controller()->apiBooksIdEdit($book, $this->updater(), $this->publisher(), $this->warmup());

        $this->assertSame(['id' => 7, 'shelf_id' => null], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame('A New Title', $book->getBookMetadata()?->getTitle());
        $this->assertSame(1, $this->flushes);
        $this->assertSame([], $this->persisted, 'The book is already managed');
        $this->assertSame([[$book, BookUpdatePublisher::RECREATE]], $this->published);
        $this->assertSame(['7'], $this->removedThumbnails, 'The thumbnails are made again even when the cover did not change');
        $this->assertSame([$book], $this->covers);
    }

    public function testRecreateOfABookOfAnotherLibraryIsNotFound(): void
    {
        $this->writeEpub('../outside/Vol 2.epub');
        $book = $this->registeredBook('/Vol 2.epub', $this->otherLibrary());

        try {
            $this->controller()->apiBooksIdEdit($book, $this->updater(), $this->publisher(), $this->warmup());
            $this->fail('A book of another library must not be recreated through this one.');
        } catch (NotFoundHttpException) {
        }
        $this->assertNull($book->getBookMetadata(), 'Its file is not even read');
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
        $this->assertSame([], $this->removedThumbnails);
    }

    public function testRecreateOfAnUnreadableFileIsUnprocessableAndWritesNothing(): void
    {
        $this->fixture->createFile('library/Fake.epub', 'This is plain text, not a zip archive.');
        $book = $this->registeredBook('/Fake.epub');

        try {
            $this->controller()->apiBooksIdEdit($book, $this->updater(), $this->publisher(), $this->warmup());
            $this->fail('A file that is not an EPUB must be refused.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode());
        }
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
    }

    public function testRecreateOfAMissingFileIsNotFound(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');
        $book = $this->registeredBook('/Gone.epub');

        [$status, $message] = $this->failureOf(fn (): Response => $this->controller()->apiBooksIdEdit($book, $this->updater(), $this->publisher(), $this->warmup()));

        $this->assertSame(Response::HTTP_NOT_FOUND, $status);
        $this->assertStringContainsString('no longer in the library', $message);
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
    }

    public function testRecreateWithoutTheLibraryFolderIsUnavailable(): void
    {
        $book = $this->registeredBook('/Saga/Vol 2.epub');

        [$status, $message] = $this->failureOf(fn (): Response => $this->controller()->apiBooksIdEdit($book, $this->updater(), $this->publisher(), $this->warmup()));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $status);
        $this->assertStringContainsString('may not be mounted', $message);
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
        $this->assertSame([], $this->removedThumbnails);
    }

    public function testADeletedBookTakesOnlyItsOwnThumbnails(): void
    {
        $book = $this->registeredBook('/Saga/Vol 2.epub')->setBookMetadata(new BookMetadata()->setCover(true));
        $cacheManager = $this->createMock(CacheManager::class);
        $cacheManager->expects($this->once())->method('remove')->with('7', ['books_thumb', 'books_cover']);

        $response = $this->controller()->apiBooksIdDelete($book, $this->publisher(), $cacheManager, $this->createStub(BookEditor::class));

        $this->assertSame(['id' => 7], json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame([[$book, BookUpdatePublisher::REMOVE]], $this->published);
    }

    public function testServesTheFileOfABook(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');

        $response = $this->controller()->apiEpubId($this->registeredBook('/Saga/Vol 2.epub'));

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame($this->fixture->path('library/Saga/Vol 2.epub'), $response->getFile()->getPathname());
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Content-Range', (string) $response->headers->get('Access-Control-Expose-Headers'));
    }

    public function testTheFileOfABookOfAnotherLibraryIsNotFound(): void
    {
        // The same relative path exists in this library: it must not be served for the other library's book
        $this->writeEpub('Vol 2.epub');
        $this->writeEpub('../outside/Vol 2.epub');

        $this->expectException(NotFoundHttpException::class);

        $this->controller()->apiEpubId($this->registeredBook('/Vol 2.epub', $this->otherLibrary()));
    }

    /**
     * Stored urls that must not be served: books are registered through POST /books, which refuses them, so these
     * can only come from a row written by hand.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function refusedUrls(): iterable
    {
        yield 'parent folder' => ['/../outside/Secret.epub', Response::HTTP_BAD_REQUEST];
        yield 'backslash' => ['/..\\outside\\Secret.epub', Response::HTTP_BAD_REQUEST];
        yield 'NUL byte' => ["/Saga/Vol 2.epub\0.jpg", Response::HTTP_BAD_REQUEST];
        yield 'empty' => ['', Response::HTTP_BAD_REQUEST];
        yield 'missing file' => ['/Saga/Vol 9.epub', Response::HTTP_NOT_FOUND];
        yield 'folder' => ['/Saga', Response::HTTP_NOT_FOUND];
    }

    #[DataProvider('refusedUrls')]
    public function testABookWhoseUrlLeavesTheLibraryIsNotServed(string $url, int $status): void
    {
        $this->writeEpub('Saga/Vol 2.epub');
        $this->writeEpub('../outside/Secret.epub');

        [$actual, $message] = $this->failureOf(fn (): Response => $this->controller()->apiEpubId($this->registeredBook($url)));

        $this->assertSame($status, $actual, $message);
    }

    public function testTheFileOfABookIsUnavailableWithoutTheLibraryFolder(): void
    {
        [$status, $message] = $this->failureOf(fn (): Response => $this->controller()->apiEpubId($this->registeredBook('/Saga/Vol 2.epub')));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $status);
        $this->assertStringContainsString('may not be mounted', $message);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function inputs(): iterable
    {
        yield 'epub' => ['/Saga/Vol 2.epub', true];
        yield 'upper-case extension' => ['/Saga/Vol 2.EPUB', true];
        yield 'empty' => ['', false];
        yield 'another extension' => ['/Saga/Vol 2.pdf', false];
        yield 'epub in the middle' => ['/Saga/Vol 2.epub.exe', false];
        // "$" would also match before a final line break
        yield 'epub followed by a line break' => ["/Saga/Vol 2.epub\n", false];
        yield 'too long' => ['/' . str_repeat('a', 255) . '.epub', false];
    }

    #[DataProvider('inputs')]
    public function testOnlyEpubPathsPassTheValidation(string $url, bool $valid): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $this->assertSame($valid, count($validator->validate(new BookAddInput($url))) === 0);
    }
}
