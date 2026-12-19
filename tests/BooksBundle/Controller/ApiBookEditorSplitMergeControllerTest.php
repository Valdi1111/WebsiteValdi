<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorSplitMergeController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorMergeInput;
use App\BooksBundle\Model\Api\EditorMergePreviewInput;
use App\BooksBundle\Model\Api\EditorSplitInput;
use App\BooksBundle\Model\Api\EditorSplitPreviewInput;
use App\BooksBundle\Service\Editor\BookSplitMerge;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The split and merge routes (README §6.18) on top of BookSplitMerge (replaced here; BookSplitMergeTest covers it):
 * their paths and methods, what each passes on and answers, files not well-formed as a 422 that lists them, a 409
 * with its reason, a book of another library "not found", and the bodies as the actions get them through the
 * application's RequestPayloadValueResolver (422 for what the DTOs refuse).
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorSplitMergeControllerTest extends KernelTestCase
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
        $class = new \ReflectionClass(ApiBookEditorSplitMergeController::class);
        $prefix = $class->getAttributes(Route::class)[0]->newInstance();
        $this->assertSame('/api/libraries/{library}/books/{book}/editor', $prefix->path);
        $this->assertSame('api_libraries_id_books_id_editor_split_merge_', $prefix->name);

        $routes = [];
        foreach (['splitPreview', 'split', 'mergePreview', 'merge'] as $method) {
            $route = $class->getMethod($method)->getAttributes(Route::class)[0]->newInstance();
            $routes[$method] = [$route->methods, $route->path, $route->name];
        }
        $this->assertSame([
            'splitPreview' => [['POST'], '/split/preview', 'split_preview'],
            'split' => [['POST'], '/split', 'split'],
            'mergePreview' => [['POST'], '/merge/preview', 'merge_preview'],
            'merge' => [['POST'], '/merge', 'merge'],
        ], $routes);
    }

    public function testTheActionsPassTheirBodyOn(): void
    {
        $answer = ['result' => ['path' => 'OEBPS/a.xhtml'], 'changed' => [], 'added' => [], 'renamed' => [], 'deleted' => [], 'state' => []];
        $controller = $this->controller(answer: $answer);
        $etag = sha1('a');

        $controller->splitPreview($this->book, new EditorSplitPreviewInput('OEBPS/a.xhtml', 3, 7));
        $controller->split($this->book, new EditorSplitInput('OEBPS/a.xhtml', $etag, 3, 7));
        $controller->mergePreview($this->book, new EditorMergePreviewInput(['OEBPS/b.xhtml', 'OEBPS/a.xhtml']));
        $response = $controller->merge($this->book, new EditorMergeInput([['path' => 'OEBPS/a.xhtml', 'etag' => $etag], ['path' => 'OEBPS/b.xhtml', 'etag' => $etag]]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($answer, json_decode($response->getContent(), true));
        $this->assertSame([
            ['splitPreview', 'OEBPS/a.xhtml', 3, 7],
            ['split', 'OEBPS/a.xhtml', $etag, 3, 7],
            ['mergePreview', ['OEBPS/b.xhtml', 'OEBPS/a.xhtml']],
            ['merge', [['path' => 'OEBPS/a.xhtml', 'etag' => $etag], ['path' => 'OEBPS/b.xhtml', 'etag' => $etag]]],
        ], $this->calls);
    }

    public function testFilesNotWellFormedAreA422ThatListsThem(): void
    {
        $files = [['path' => 'OEBPS/Text/a.xhtml', 'line' => 3, 'message' => 'Opening and ending tag mismatch']];
        $controller = $this->controller(throw: new EditorFilesNotWellFormedException($files));

        foreach ([
            $controller->splitPreview($this->book, new EditorSplitPreviewInput('OEBPS/a.xhtml', 1, 1)),
            $controller->split($this->book, new EditorSplitInput('OEBPS/a.xhtml', sha1('a'), 1, 1)),
            $controller->mergePreview($this->book, new EditorMergePreviewInput(['OEBPS/a.xhtml', 'OEBPS/b.xhtml'])),
            $controller->merge($this->book, new EditorMergeInput([['path' => 'OEBPS/a.xhtml', 'etag' => sha1('a')], ['path' => 'OEBPS/b.xhtml', 'etag' => sha1('b')]])),
        ] as $response) {
            $this->assertSame(422, $response->getStatusCode());
            $body = json_decode($response->getContent(), true);
            $this->assertSame($files, $body['not_well_formed']);
            $this->assertStringContainsString('not well-formed', $body['detail']);
        }
    }

    /**
     * @return iterable<string, array{\Throwable, int}>
     */
    public static function exceptions(): iterable
    {
        yield 'no such file' => [new EditorNotFoundException('The book has no file "a.xhtml".'), 404];
        yield 'changed since the preview' => [new EditorConflictException(EditorConflictException::REASON_ETAG, '"a.xhtml" changed since the split was previewed.'), 409];
        yield 'refused' => [new EditorException('Nothing is after the cursor: the second part would be empty.'), 422];
    }

    #[DataProvider('exceptions')]
    public function testTheExceptionsBecomeHttpAnswers(\Throwable $exception, int $status): void
    {
        $response = $this->controller(throw: $exception)->split($this->book, new EditorSplitInput('OEBPS/a.xhtml', sha1('a'), 1, 1));

        $this->assertSame($status, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame($exception->getMessage(), $body['detail']);
        if ($exception instanceof EditorConflictException) {
            $this->assertSame('etag_mismatch', $body['reason']);
        }
    }

    public function testABookOfAnotherLibraryIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        try {
            $this->controller()->mergePreview($book, new EditorMergePreviewInput(['OEBPS/a.xhtml', 'OEBPS/b.xhtml']));
            $this->fail('A book of another library was found.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertSame([], $this->calls);
    }

    public function testTheBodiesAreBound(): void
    {
        $etag = sha1('a');

        $this->assertEquals(new EditorSplitPreviewInput('OEBPS/a.xhtml', 12, 40), $this->bind('splitPreview', EditorSplitPreviewInput::class, ['path' => 'OEBPS/a.xhtml', 'line' => 12, 'column' => 40]));
        $this->assertEquals(new EditorSplitInput('OEBPS/a.xhtml', $etag, 12, 40), $this->bind('split', EditorSplitInput::class, ['path' => 'OEBPS/a.xhtml', 'etag' => $etag, 'line' => 12, 'column' => 40]));
        $this->assertEquals(new EditorMergePreviewInput(['OEBPS/a.xhtml', 'OEBPS/b.xhtml']), $this->bind('mergePreview', EditorMergePreviewInput::class, ['paths' => ['OEBPS/a.xhtml', 'OEBPS/b.xhtml']]));
        $this->assertEquals(
            new EditorMergeInput([['path' => 'OEBPS/a.xhtml', 'etag' => $etag], ['path' => 'OEBPS/b.xhtml', 'etag' => $etag]]),
            $this->bind('merge', EditorMergeInput::class, ['files' => [['path' => 'OEBPS/a.xhtml', 'etag' => $etag], ['path' => 'OEBPS/b.xhtml', 'etag' => $etag]]]),
        );
    }

    /**
     * @return iterable<string, array{string, class-string, array<string, mixed>}>
     */
    public static function refusedBodies(): iterable
    {
        yield 'split without a path' => ['splitPreview', EditorSplitPreviewInput::class, ['path' => '', 'line' => 1, 'column' => 1]];
        yield 'line 0' => ['splitPreview', EditorSplitPreviewInput::class, ['path' => 'a.xhtml', 'line' => 0, 'column' => 1]];
        yield 'column 0' => ['split', EditorSplitInput::class, ['path' => 'a.xhtml', 'etag' => sha1('a'), 'line' => 1, 'column' => 0]];
        yield 'split without the etag' => ['split', EditorSplitInput::class, ['path' => 'a.xhtml', 'line' => 1, 'column' => 1]];
        yield 'split with an etag that is not a sha1' => ['split', EditorSplitInput::class, ['path' => 'a.xhtml', 'etag' => 'abc', 'line' => 1, 'column' => 1]];
        yield 'one page to merge' => ['mergePreview', EditorMergePreviewInput::class, ['paths' => ['a.xhtml']]];
        yield 'an empty path to merge' => ['mergePreview', EditorMergePreviewInput::class, ['paths' => ['a.xhtml', '']]];
        yield 'a merge of one page' => ['merge', EditorMergeInput::class, ['files' => [['path' => 'a.xhtml', 'etag' => sha1('a')]]]];
        yield 'a merged page without its etag' => ['merge', EditorMergeInput::class, ['files' => [['path' => 'a.xhtml', 'etag' => sha1('a')], ['path' => 'b.xhtml']]]];
    }

    /**
     * @param class-string         $type
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedBodies')]
    public function testARefusedBodyIsA422(string $action, string $type, array $body): void
    {
        try {
            $this->bind($action, $type, $body);
            $this->fail('The body must be refused.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getStatusCode(), $e->getMessage());
        }
    }

    /**
     * Binds a JSON body as the kernel does for the #[MapRequestPayload] argument of an action.
     *
     * @param class-string         $type
     * @param array<string, mixed> $body
     */
    private function bind(string $action, string $type, array $body): object
    {
        self::bootKernel();
        $resolver = static::getContainer()->get('argument_resolver.request_payload');
        $this->assertInstanceOf(RequestPayloadValueResolver::class, $resolver);

        $argument = $this->argument($action, $type);
        $request = Request::create('/api/libraries/3/books/5/editor/' . $action, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
        $resolved = [...$resolver->resolve($request, $argument)];
        $this->assertCount(1, $resolved);
        $this->assertInstanceOf(MapRequestPayload::class, $resolved[0]);

        $event = new ControllerArgumentsEvent(self::$kernel, static fn (): null => null, $resolved, $request, HttpKernelInterface::MAIN_REQUEST);
        $resolver->onKernelControllerArguments($event);
        $arguments = $event->getArguments();
        $this->assertInstanceOf($type, $arguments[0]);

        return $arguments[0];
    }

    /**
     * @param class-string $type
     */
    private function argument(string $action, string $type): ArgumentMetadata
    {
        $arguments = (new ArgumentMetadataFactory())->createArgumentMetadata(
            [ApiBookEditorSplitMergeController::class, $action],
            new \ReflectionMethod(ApiBookEditorSplitMergeController::class, $action),
        );
        foreach ($arguments as $argument) {
            if ($argument->getType() === $type) {
                return $argument;
            }
        }
        $this->fail(sprintf('%s() has no %s argument.', $action, $type));
    }

    private function controller(array $answer = [], ?\Throwable $throw = null): ApiBookEditorSplitMergeController
    {
        $service = $this->createStub(BookSplitMerge::class);
        $record = function (array $call) use ($answer, $throw): array {
            $this->calls[] = $call;
            if ($throw !== null) {
                throw $throw;
            }

            return $answer;
        };
        $service->method('splitPreview')->willReturnCallback(fn (Book $book, string $path, int $line, int $column): array => $record(['splitPreview', $path, $line, $column]));
        $service->method('split')->willReturnCallback(fn (Book $book, string $path, string $etag, int $line, int $column): array => $record(['split', $path, $etag, $line, $column]));
        $service->method('mergePreview')->willReturnCallback(fn (Book $book, array $paths): array => $record(['mergePreview', $paths]));
        $service->method('merge')->willReturnCallback(fn (Book $book, array $files): array => $record(['merge', $files]));

        $controller = new ApiBookEditorSplitMergeController($service);
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }
}
