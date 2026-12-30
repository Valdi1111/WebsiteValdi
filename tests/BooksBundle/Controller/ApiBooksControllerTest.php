<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\Editor\BookEditor;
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

/**
 * The delete and the two routes that serve the file of a book, on a temporary library with the real locator:
 * - delete: drops the thumbnails of the book, and not the ones of the manga with the same id;
 * - the file routes: confined to the library, 404 for a book of another library.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database
 * (#[ResolveEntityFromRoute], #[MapEntity], the user provider).
 */
class ApiBooksControllerTest extends TestCase
{
    private const int LIBRARY_ID = 3;

    private EpubFixture $fixture;
    private Library $library;

    /** @var list<array{Book, string}> */
    private array $published = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('outside/Secret.epub', 'outside');
        mkdir($this->fixture->path('library'));
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, self::LIBRARY_ID);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function controller(): ApiBooksController
    {
        $controller = new ApiBooksController($this->createStub(EntityManagerInterface::class), new BookFileLocator());
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }

    private function publisher(): BookUpdatePublisher
    {
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            $this->published[] = [$book, $action];
        });

        return $publisher;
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
        $this->fixture->createFile('library/Saga/Vol 2.epub', 'book');

        $response = $this->controller()->apiEpubId($this->registeredBook('/Saga/Vol 2.epub'));

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame($this->fixture->path('library/Saga/Vol 2.epub'), $response->getFile()->getPathname());
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Content-Range', (string) $response->headers->get('Access-Control-Expose-Headers'));
    }

    public function testTheFileOfABookOfAnotherLibraryIsNotFound(): void
    {
        // The same relative path exists in this library: it must not be served for the other library's book
        $this->fixture->createFile('library/Vol 2.epub', 'book');
        $this->fixture->createFile('outside/Vol 2.epub', 'book');

        $this->expectException(NotFoundHttpException::class);

        $this->controller()->apiEpubId($this->registeredBook('/Vol 2.epub', $this->otherLibrary()));
    }

    /**
     * Stored urls that must not be served: books are registered by BookAdder, which refuses them, so these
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
        $this->fixture->createFile('library/Saga/Vol 2.epub', 'book');
        $this->fixture->createFile('outside/Secret.epub', 'book');

        [$actual, $message] = $this->failureOf(fn (): Response => $this->controller()->apiEpubId($this->registeredBook($url)));

        $this->assertSame($status, $actual, $message);
    }

    public function testTheFileOfABookIsUnavailableWithoutTheLibraryFolder(): void
    {
        [$status, $message] = $this->failureOf(fn (): Response => $this->controller()->apiEpubId($this->registeredBook('/Saga/Vol 2.epub')));

        $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $status);
        $this->assertStringContainsString('may not be mounted', $message);
    }
}
