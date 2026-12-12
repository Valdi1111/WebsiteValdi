<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorSearchController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorReplaceFileInput;
use App\BooksBundle\Model\Api\EditorReplaceInput;
use App\BooksBundle\Model\Api\EditorSearchInput;
use App\BooksBundle\Model\EditorSearchScope;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\BookFindReplace;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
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

/**
 * The find and replace routes (README §6.11) on top of BookFindReplace (replaced here; BookFindReplaceTest covers
 * it):
 * - a book of another library is "not found"; the answers are the service's, as JSON;
 * - the editor's exceptions become 404/409 (with its reason)/422, and a pattern that does not compile is a 422 with
 *   PCRE's message (the real service, which refuses it before reading the book);
 * - the bodies as the actions get them, through the application's RequestPayloadValueResolver: snake_case keys,
 *   the scope, the files of a Replace as objects with their skipped matches; 422 for what the DTOs refuse.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorSearchControllerTest extends KernelTestCase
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

    public function testABookOfAnotherLibraryIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->controller()->search($book, new EditorSearchInput(find: 'a')));
        $this->assertStatus(404, fn () => $this->controller()->replace($book, new EditorReplaceInput(new EditorSearchInput(find: 'a'), [new EditorReplaceFileInput('a.xhtml', sha1('a'))])));
        $this->assertSame([], $this->calls);
    }

    public function testSearchAnswersTheDryRun(): void
    {
        $result = ['matches' => [['path' => 'a.xhtml', 'index' => 0, 'line' => 1, 'column' => 2]], 'total' => 1, 'capped' => false, 'files' => [], 'searched' => 1, 'skipped' => []];
        $input = new EditorSearchInput(find: 'cat', replace: 'dog');

        $response = $this->controller(answer: $result)->search($this->book, $input);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($result, json_decode($response->getContent(), true));
        $this->assertSame([['search', $input]], $this->calls);
    }

    public function testReplaceGivesTheSearchAndTheFiles(): void
    {
        $result = ['result' => ['replaced' => 2, 'files' => [['path' => 'a.xhtml', 'replaced' => 2]]], 'changed' => [['path' => 'a.xhtml', 'etag' => sha1('b')]], 'state' => ['dirty' => true]];
        $search = new EditorSearchInput(find: 'cat', replace: 'dog');
        $files = [new EditorReplaceFileInput('a.xhtml', sha1('a'), [1])];

        $response = $this->controller(answer: $result)->replace($this->book, new EditorReplaceInput($search, $files));

        $this->assertSame($result, json_decode($response->getContent(), true));
        $this->assertSame([['replace', $search, $files]], $this->calls);
    }

    public function testAFileChangedSinceTheSearchIsA409WithItsReason(): void
    {
        $controller = $this->controller(throw: new EditorConflictException(EditorConflictException::REASON_ETAG, 'Changed since the search.'));

        $response = $controller->replace($this->book, new EditorReplaceInput(new EditorSearchInput(find: 'a'), [new EditorReplaceFileInput('a.xhtml', sha1('a'))]));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(['title' => 'Conflict', 'status' => 409, 'detail' => 'Changed since the search.', 'reason' => 'etag_mismatch'], json_decode($response->getContent(), true));
    }

    /**
     * @return iterable<string, array{\Throwable, int}>
     */
    public static function exceptions(): iterable
    {
        yield 'no session' => [new EditorNotFoundException('The book is not open in the editor.'), 404];
        yield 'cannot be replaced' => [new EditorException('"a.xhtml" is not UTF-8: nothing was replaced.'), 422];
    }

    #[DataProvider('exceptions')]
    public function testTheExceptionsBecomeHttpAnswers(\Throwable $exception, int $status): void
    {
        $this->assertStatus($status, fn () => $this->controller(throw: $exception)->search($this->book, new EditorSearchInput(find: 'a')));
    }

    public function testAPatternThatDoesNotCompileIsA422WithPcresMessage(): void
    {
        $controller = new ApiBookEditorSearchController(new BookFindReplace($this->createStub(BookEditor::class), new EpubTreeBuilder()));
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        try {
            $controller->search($this->book, new EditorSearchInput(find: '<p class="(', regex: true));
            $this->fail('The pattern compiled.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame('The regular expression is not valid: missing closing parenthesis at offset 11.', $e->getMessage());
        }
    }

    public function testTheSearchBodyIsBound(): void
    {
        $input = $this->bind('search', EditorSearchInput::class, [
            'find' => 'c(a)t',
            'replace' => '$1',
            'regex' => true,
            'scope' => 'current',
            'path' => 'OEBPS/Text/a.xhtml',
            'case_sensitive' => true,
            'dot_all' => true,
            'minimal' => true,
            'whole_words' => true,
        ]);

        $this->assertEquals(new EditorSearchInput('c(a)t', '$1', true, EditorSearchScope::Current, 'OEBPS/Text/a.xhtml', true, true, true, true), $input);
        $this->assertEquals(new EditorSearchInput(find: 'cat'), $this->bind('search', EditorSearchInput::class, ['find' => 'cat']), 'the defaults: normal mode, the HTML files, no option');
    }

    public function testTheReplaceBodyIsBound(): void
    {
        $input = $this->bind('replace', EditorReplaceInput::class, [
            'search' => ['find' => 'cat', 'replace' => 'dog', 'scope' => 'all'],
            'files' => [
                ['path' => 'OEBPS/Text/a.xhtml', 'etag' => sha1('a'), 'skip' => [0, 2]],
                ['path' => 'OEBPS/Text/b.xhtml', 'etag' => sha1('b')],
            ],
        ]);

        $this->assertEquals(new EditorReplaceInput(new EditorSearchInput(find: 'cat', replace: 'dog', scope: EditorSearchScope::All), [
            new EditorReplaceFileInput('OEBPS/Text/a.xhtml', sha1('a'), [0, 2]),
            new EditorReplaceFileInput('OEBPS/Text/b.xhtml', sha1('b')),
        ]), $input);
    }

    /**
     * @return iterable<string, array{string, class-string, array<string, mixed>}>
     */
    public static function refusedBodies(): iterable
    {
        yield 'nothing to find' => ['search', EditorSearchInput::class, ['find' => '']];
        yield 'unknown scope' => ['search', EditorSearchInput::class, ['find' => 'a', 'scope' => 'everything']];
        yield 'current file missing' => ['search', EditorSearchInput::class, ['find' => 'a', 'scope' => 'current']];
        yield 'replace without the search' => ['replace', EditorReplaceInput::class, ['files' => [['path' => 'a.xhtml', 'etag' => sha1('a')]]]];
        yield 'replace without files' => ['replace', EditorReplaceInput::class, ['search' => ['find' => 'a'], 'files' => []]];
        yield 'replace with an invalid search' => ['replace', EditorReplaceInput::class, ['search' => ['find' => ''], 'files' => [['path' => 'a.xhtml', 'etag' => sha1('a')]]]];
        yield 'file without its etag' => ['replace', EditorReplaceInput::class, ['search' => ['find' => 'a'], 'files' => [['path' => 'a.xhtml']]]];
        yield 'negative skip' => ['replace', EditorReplaceInput::class, ['search' => ['find' => 'a'], 'files' => [['path' => 'a.xhtml', 'etag' => sha1('a'), 'skip' => [-1]]]]];
        yield 'skip not a number' => ['replace', EditorReplaceInput::class, ['search' => ['find' => 'a'], 'files' => [['path' => 'a.xhtml', 'etag' => sha1('a'), 'skip' => ['first']]]]];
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
            [ApiBookEditorSearchController::class, $action],
            new \ReflectionMethod(ApiBookEditorSearchController::class, $action),
        );
        foreach ($arguments as $argument) {
            if ($argument->getType() === $type) {
                return $argument;
            }
        }
        $this->fail(sprintf('%s() has no %s argument.', $action, $type));
    }

    private function controller(array $answer = [], ?\Throwable $throw = null): ApiBookEditorSearchController
    {
        $findReplace = $this->createStub(BookFindReplace::class);
        $findReplace->method('search')->willReturnCallback(function (Book $book, EditorSearchInput $search) use ($answer, $throw): array {
            $this->calls[] = ['search', $search];

            return $throw === null ? $answer : throw $throw;
        });
        $findReplace->method('replace')->willReturnCallback(function (Book $book, EditorSearchInput $search, array $files) use ($answer, $throw): array {
            $this->calls[] = ['replace', $search, $files];

            return $throw === null ? $answer : throw $throw;
        });

        $controller = new ApiBookEditorSearchController($findReplace);
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }

    private function assertStatus(int $status, callable $action): void
    {
        try {
            $response = $action();
            $this->assertSame($status, $response->getStatusCode());
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }
}
