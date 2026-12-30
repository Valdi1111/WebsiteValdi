<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\BookFileStatus;
use App\BooksBundle\Normalizer\BookNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookCoverLoader;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\BooksBundle\Service\FileChecker;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * What the API says of a book whose file is not there, on a temporary library with the real locator:
 * - POST …/books/file-status ("Check files", admins): the ids of the books whose file is missing, and whether the
 *   library can be reached; when it cannot, no book is reported (FileCheckerTest has what is saved);
 * - GET …/books/{book} and …/metadata give `file_status` to the serializer (BookNormalizerTest: it is in the answer);
 * - GET …/cover: 404 for a missing file, 503 when the library cannot be reached, with a message for the user.
 *
 * The actions are called directly, as in ApiBooksControllerTest (which covers the .epub).
 */
class ApiBooksFileStatusTest extends KernelTestCase
{
    private const int LIBRARY_ID = 3;

    private EpubFixture $fixture;
    private Library $library;

    /** @var array<string, mixed> context of the last serialization */
    private array $context = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('library/Saga/Vol 1.epub', 'one');
        mkdir($this->fixture->path('unmounted'));
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->path('library'));
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, self::LIBRARY_ID);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    private function controller(): ApiBooksController
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(function (mixed $data, string $format, array $context): string {
            $this->context = $context;

            return json_encode($data instanceof Book ? ['id' => $data->getId()] : $data, JSON_THROW_ON_ERROR);
        });
        $container = new Container();
        $container->set('serializer', $serializer);
        $controller = new ApiBooksController($this->createStub(EntityManagerInterface::class), new BookFileLocator());
        $controller->setLibrary($this->library);
        $controller->setContainer($container);

        return $controller;
    }

    private function book(string $url): Book
    {
        $book = (new Book())->setUrl($url)->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);

        return $book;
    }

    /**
     * @param array<int, string> $books paths by id
     *
     * @return array<string, mixed>
     */
    private function check(array $books): array
    {
        $repository = $this->createMock(BookRepository::class);
        $repository->expects($this->once())->method('getFilePaths')->with($this->library)
            ->willReturn(array_map(static fn (int $id, string $url): array => ['id' => $id, 'url' => $url, 'missing' => false], array_keys($books), $books));
        $checker = new FileChecker($repository, new BookFileLocator(), $this->createStub(BookUpdatePublisher::class), $this->createStub(EntityManagerInterface::class));

        $response = $this->controller()->apiBooksFileStatus($checker);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());

        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testCheckFilesAnswersTheBooksWithoutFile(): void
    {
        $this->assertSame(['library_available' => true, 'missing' => [8, 9]], $this->check([7 => '/Saga/Vol 1.epub', 8 => '/Saga/Vol 2.epub', 9 => '/Gone/Vol 1.epub']));
    }

    public function testCheckFilesWithEveryFileInPlace(): void
    {
        $this->assertSame(['library_available' => true, 'missing' => []], $this->check([7 => '/Saga/Vol 1.epub']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unavailableFolders(): iterable
    {
        yield 'the folder is gone' => ['no-such-library'];
        yield 'an empty mount point' => ['unmounted'];
    }

    #[DataProvider('unavailableFolders')]
    public function testCheckFilesReportsNoBookWithoutTheLibraryFolder(string $folder): void
    {
        $this->library->setBasePath($this->fixture->path($folder));

        $this->assertSame(['library_available' => false, 'missing' => []], $this->check([7 => '/Saga/Vol 1.epub']));
    }

    public function testCheckFilesIsForTheAdminsAndIsNotTakenForABook(): void
    {
        $attributes = (new \ReflectionMethod(ApiBooksController::class, 'apiBooksFileStatus'))->getAttributes(IsGranted::class);
        $this->assertCount(1, $attributes);
        $this->assertSame('ROLE_ADMIN_BOOKS', $attributes[0]->newInstance()->attribute);

        $router = self::getContainer()->get(RouterInterface::class);
        $host = parse_url($router->generate('books_api_libraries_id_books_file_status', ['library' => 1], RouterInterface::ABSOLUTE_URL), PHP_URL_HOST);
        $router->setContext(new RequestContext(method: 'POST', host: (string) $host));
        try {
            $match = $router->match('/api/libraries/1/books/file-status');
        } catch (ResourceNotFoundException) {
            $this->fail('The route does not match.');
        }
        $this->assertSame('books_api_libraries_id_books_file_status', $match['_route']);
    }

    /**
     * @return iterable<string, array{string, string, BookFileStatus}>
     */
    public static function statuses(): iterable
    {
        yield 'in place' => ['library', '/Saga/Vol 1.epub', BookFileStatus::Available];
        yield 'missing' => ['library', '/Saga/Vol 2.epub', BookFileStatus::Missing];
        yield 'library folder gone' => ['no-such-library', '/Saga/Vol 1.epub', BookFileStatus::LibraryUnavailable];
        yield 'empty mount point' => ['unmounted', '/Saga/Vol 1.epub', BookFileStatus::LibraryUnavailable];
    }

    #[DataProvider('statuses')]
    public function testASingleBookCarriesTheStatusOfItsFile(string $folder, string $url, BookFileStatus $status): void
    {
        $this->library->setBasePath($this->fixture->path($folder));

        $this->controller()->apiBooksIdGet($this->book($url));
        $this->assertSame($status, $this->context[BookNormalizer::FILE_STATUS] ?? null, 'The reader');

        $this->controller()->apiBooksIdMetadata($this->book($url));
        $this->assertSame($status, $this->context[BookNormalizer::FILE_STATUS] ?? null, 'The detail drawer');
        $this->assertSame(['book:metadata'], $this->context['groups']);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function missingCovers(): iterable
    {
        yield 'missing file' => ['library', Response::HTTP_NOT_FOUND, 'no longer in the library'];
        yield 'library folder gone' => ['no-such-library', Response::HTTP_SERVICE_UNAVAILABLE, 'may not be mounted'];
        yield 'empty mount point' => ['unmounted', Response::HTTP_SERVICE_UNAVAILABLE, 'may not be mounted'];
    }

    #[DataProvider('missingCovers')]
    public function testTheCoverOfABookWithoutFile(string $folder, int $status, string $message): void
    {
        $this->library->setBasePath($this->fixture->path($folder));
        $book = $this->book('/Saga/Vol 2.epub');

        $response = $this->controller()->apiBooksIdCoverGet($book, $this->coverLoader($book));

        $this->assertSame($status, $response->getStatusCode());
        $problem = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($message, $problem['detail']);
    }

    public function testABookWithoutCoverIsStillNotFound(): void
    {
        $this->fixture->create(EpubFixture::opf('<dc:title>No cover</dc:title>'), name: 'library/NoCover.epub');
        $book = $this->book('/NoCover.epub');

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Cover file not found.');

        $this->controller()->apiBooksIdCoverGet($book, $this->coverLoader($book));
    }

    private function coverLoader(Book $book): BookCoverLoader
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('find')->willReturn($book);

        return new BookCoverLoader($repository, new BookFileLocator(), new EpubMetadataExtractor(new EpubPackageReader()), $this->createStub(CoverStore::class));
    }
}
