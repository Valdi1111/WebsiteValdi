<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorBackupController;
use App\BooksBundle\Controller\ApiBookEditorController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorRestoreInput;
use App\BooksBundle\Service\Editor\BookBackup;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The .bak routes (README §6.17) on top of BookBackup (replaced here; BookBackupTest covers it): their paths and
 * methods, the comparison and the restore answered as the service answers them, a file of the .bak served with the
 * headers of the working copy's files (media type, CSP, nosniff, no-cache, ETag, 304), 404 and 422 with their
 * message, a book of another library "not found", and the restore body bound by the application's
 * RequestPayloadValueResolver (paths or all, one or the other).
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorBackupControllerTest extends KernelTestCase
{
    private Library $library;
    private Book $book;

    /** @var list<array<mixed>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->library = (new Library())->setName('Test')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, 3);
        $this->book = (new Book())->setUrl('/Book.epub')->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, 5);
    }

    public function testTheRoutes(): void
    {
        $class = new \ReflectionClass(ApiBookEditorBackupController::class);
        $prefix = $class->getAttributes(Route::class)[0]->newInstance();
        $this->assertSame('/api/libraries/{library}/books/{book}/editor', $prefix->path);
        $this->assertSame('api_libraries_id_books_id_editor_backup_', $prefix->name);

        $routes = [];
        foreach (['compare', 'fileGet', 'restore'] as $method) {
            $route = $class->getMethod($method)->getAttributes(Route::class)[0]->newInstance();
            $routes[$method] = [$route->methods, $route->path, $route->name];
        }
        $this->assertSame([
            'compare' => [['GET'], '/backup', 'compare'],
            'fileGet' => [['GET'], '/backup/files/{path}', 'file_get'],
            'restore' => [['POST'], '/backup/restore', 'restore'],
        ], $routes);
    }

    public function testTheComparisonAndTheRestoreAreAnsweredAsTheServiceAnswers(): void
    {
        $comparison = ['exists' => true, 'name' => 'Book.epub.bak', 'size' => 10, 'modified' => '2026-12-19T10:00:00+00:00', 'files' => [], 'identical' => 3];
        $change = ['result' => ['restored' => ['OEBPS/a.css'], 'added' => [], 'deleted' => []], 'changed' => [['path' => 'OEBPS/a.css', 'etag' => sha1('a')]], 'added' => [], 'renamed' => [], 'deleted' => [], 'state' => ['modified_count' => 0]];
        $controller = $this->controller(comparison: $comparison, change: $change);

        $this->assertSame($comparison, json_decode($controller->compare($this->book)->getContent(), true));
        $this->assertSame($change, json_decode($controller->restore($this->book, new EditorRestoreInput(['OEBPS/a.css']))->getContent(), true));
        $controller->restore($this->book, new EditorRestoreInput(all: true));
        $this->assertSame([['compare'], ['restore', ['OEBPS/a.css'], false], ['restore', [], true]], $this->calls);
    }

    public function testAFileOfTheBakIsServedLikeAFileOfTheWorkingCopy(): void
    {
        $response = $this->controller()->fileGet(new Request(), $this->book, 'OEBPS/Text/a.xhtml');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('<html/>', $response->getContent());
        $this->assertSame('application/xhtml+xml', $response->headers->get('Content-Type'));
        $this->assertSame(ApiBookEditorController::CONTENT_SECURITY_POLICY, $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('"' . sha1('<html/>') . '"', $response->headers->get('ETag'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $this->assertSame([['read', 'OEBPS/Text/a.xhtml']], $this->calls);

        // Unchanged, even with the ETag as a compressing proxy gives it back
        $request = new Request();
        $request->headers->set('If-None-Match', '"' . sha1('<html/>') . '-zstd"');
        $response = $this->controller()->fileGet($request, $this->book, 'OEBPS/Text/a.xhtml');
        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    public function testTheEditorsExceptionsBecomeHttpAnswersWithTheirMessage(): void
    {
        $response = $this->controller(throw: new EditorNotFoundException('The .bak has no file "OEBPS/none.xhtml".'))->fileGet(new Request(), $this->book, 'OEBPS/none.xhtml');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('The .bak has no file "OEBPS/none.xhtml".', json_decode($response->getContent(), true)['detail']);

        $response = $this->controller(throw: new EditorException('The .bak cannot be read safely.'))->compare($this->book);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('The .bak cannot be read safely.', json_decode($response->getContent(), true)['detail']);

        $response = $this->controller(throw: new EditorException('The book has no .bak to restore from.'))->restore($this->book, new EditorRestoreInput(all: true));
        $this->assertSame(422, $response->getStatusCode());
    }

    public function testABookOfAnotherLibraryIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        try {
            $this->controller()->restore($book, new EditorRestoreInput(all: true));
            $this->fail('A book of another library was found.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertSame([], $this->calls);
    }

    public function testTheRestoreBodyIsBound(): void
    {
        $this->assertEquals(new EditorRestoreInput(['OEBPS/a.css', 'OEBPS/b.xhtml']), $this->bind(['paths' => ['OEBPS/a.css', 'OEBPS/b.xhtml']]));
        $this->assertEquals(new EditorRestoreInput(all: true), $this->bind(['all' => true]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedBodies(): iterable
    {
        yield 'neither paths nor all' => [[]];
        yield 'no path and not all' => [['paths' => [], 'all' => false]];
        yield 'both' => [['paths' => ['OEBPS/a.css'], 'all' => true]];
        yield 'an empty path' => [['paths' => ['']]];
        yield 'a path that is not a string' => [['paths' => [['OEBPS/a.css']]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedBodies')]
    public function testARefusedRestoreBodyIsA422(array $body): void
    {
        try {
            $this->bind($body);
            $this->fail('The body must be refused.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode(), $e->getMessage());
        }
    }

    /**
     * Binds a JSON body as the kernel does for the #[MapRequestPayload] argument of restore().
     *
     * @param array<string, mixed> $body
     */
    private function bind(array $body): EditorRestoreInput
    {
        self::bootKernel();
        $resolver = static::getContainer()->get('argument_resolver.request_payload');
        $this->assertInstanceOf(RequestPayloadValueResolver::class, $resolver);

        $argument = null;
        foreach ((new ArgumentMetadataFactory())->createArgumentMetadata([ApiBookEditorBackupController::class, 'restore'], new \ReflectionMethod(ApiBookEditorBackupController::class, 'restore')) as $candidate) {
            if ($candidate->getType() === EditorRestoreInput::class) {
                $argument = $candidate;
            }
        }
        $this->assertNotNull($argument);
        $request = Request::create('/api/libraries/3/books/5/editor/backup/restore', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
        $resolved = [...$resolver->resolve($request, $argument)];
        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(MapRequestPayload::class, $resolved[0]);

        $event = new ControllerArgumentsEvent(self::$kernel, static fn (): null => null, $resolved, $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);
        $input = $event->getArguments()[0];
        $this->assertInstanceOf(EditorRestoreInput::class, $input);

        return $input;
    }

    private function controller(array $comparison = [], array $change = [], ?\Throwable $throw = null): ApiBookEditorBackupController
    {
        $service = $this->createStub(BookBackup::class);
        $record = function (array $call, mixed $answer) use ($throw): mixed {
            $this->calls[] = $call;
            if ($throw !== null) {
                throw $throw;
            }

            return $answer;
        };
        $service->method('compare')->willReturnCallback(fn (): array => $record(['compare'], $comparison));
        $service->method('readFile')->willReturnCallback(fn (Book $book, string $path): array => $record(['read', $path], [
            'path' => $path,
            'content' => '<html/>',
            'media_type' => 'application/xhtml+xml',
            'etag' => sha1('<html/>'),
        ]));
        $service->method('restore')->willReturnCallback(fn (Book $book, array $paths, bool $all): array => $record(['restore', $paths, $all], $change));

        $controller = new ApiBookEditorBackupController($service);
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }
}
