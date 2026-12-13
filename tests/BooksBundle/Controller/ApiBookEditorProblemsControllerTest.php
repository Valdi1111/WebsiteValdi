<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorProblemsController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorMendInput;
use App\BooksBundle\Model\Api\EditorMendPreviewInput;
use App\BooksBundle\Service\Editor\BookWellFormedness;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validation;

/**
 * The well-formedness and Mend routes (README §6.9) on top of BookWellFormedness (replaced here;
 * BookWellFormednessTest covers it): their paths and methods, the answers passed through as JSON, a book of another
 * library or without a session "not found", and the validation of the two bodies.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorProblemsControllerTest extends TestCase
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
        $class = new \ReflectionClass(ApiBookEditorProblemsController::class);
        $prefix = $class->getAttributes(Route::class)[0]->newInstance();
        $this->assertSame('/api/libraries/{library}/books/{book}/editor', $prefix->path);
        $this->assertSame('api_libraries_id_books_id_editor_problems_', $prefix->name);

        $routes = [];
        foreach (['problems', 'mendPreview', 'mend'] as $method) {
            $route = $class->getMethod($method)->getAttributes(Route::class)[0]->newInstance();
            $routes[$method] = [$route->methods[0], $route->path, $route->name];
        }
        $this->assertSame([
            'problems' => ['GET', '/problems', 'list'],
            'mendPreview' => ['POST', '/mend/preview', 'mend_preview'],
            'mend' => ['POST', '/mend', 'mend'],
        ], $routes);
    }

    public function testTheProblemsOfTheBook(): void
    {
        $problems = ['problems' => [['path' => 'a.xhtml', 'line' => 2, 'column' => 3, 'severity' => 'error', 'message' => 'x', 'source' => 'XML']], 'checked' => 1, 'not_well_formed' => [], 'skipped' => []];

        $response = $this->controller(answer: $problems)->problems($this->book);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($problems, json_decode($response->getContent(), true));
        $this->assertSame([['problems']], $this->calls);
    }

    public function testMendsPreviewWithAndWithoutPaths(): void
    {
        $this->controller(answer: ['files' => [], 'skipped' => []])->mendPreview($this->book);
        $this->controller(answer: ['files' => [], 'skipped' => []])->mendPreview($this->book, new EditorMendPreviewInput(['OEBPS/a.xhtml']));

        $this->assertSame([['preview', null], ['preview', ['OEBPS/a.xhtml']]], $this->calls);
    }

    public function testMendGivesTheFilesAndAnswersTheChange(): void
    {
        $files = [['path' => 'OEBPS/a.xhtml', 'etag' => sha1('a')]];
        $change = ['result' => ['mended' => ['OEBPS/a.xhtml'], 'skipped' => []], 'changed' => [['path' => 'OEBPS/a.xhtml', 'etag' => sha1('b')]], 'state' => ['dirty' => true]];

        $response = $this->controller(answer: $change)->mend($this->book, new EditorMendInput($files));

        $this->assertSame($change, json_decode($response->getContent(), true));
        $this->assertSame([['mend', $files]], $this->calls);
    }

    public function testABookOfAnotherLibraryOrWithoutASessionIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->controller()->problems($book));
        $this->assertSame([], $this->calls);
        $this->assertStatus(404, fn () => $this->controller(throw: new EditorNotFoundException('The book is not open in the editor.'))->mendPreview($this->book));
    }

    public function testTheBodiesAreValidated(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $this->assertCount(0, $validator->validate(new EditorMendPreviewInput()));
        $this->assertCount(0, $validator->validate(new EditorMendPreviewInput(['OEBPS/a.xhtml'])));
        $this->assertGreaterThan(0, count($validator->validate(new EditorMendPreviewInput([]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorMendPreviewInput(['']))));

        $this->assertCount(0, $validator->validate(new EditorMendInput([['path' => 'OEBPS/a.xhtml', 'etag' => sha1('a')]])));
        $this->assertGreaterThan(0, count($validator->validate(new EditorMendInput([]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorMendInput([['path' => 'OEBPS/a.xhtml', 'etag' => 'not-a-sha1']]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorMendInput([['path' => 'OEBPS/a.xhtml']]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorMendInput([['path' => '', 'etag' => sha1('a')]]))));
    }

    private function controller(array $answer = [], ?\Throwable $throw = null): ApiBookEditorProblemsController
    {
        $service = $this->createStub(BookWellFormedness::class);
        $result = function (mixed $value) use ($throw): mixed {
            if ($throw !== null) {
                throw $throw;
            }

            return $value;
        };
        $service->method('problems')->willReturnCallback(function () use ($result, $answer): array {
            $this->calls[] = ['problems'];

            return $result($answer);
        });
        $service->method('mendPreview')->willReturnCallback(function (Book $book, ?array $paths = null) use ($result, $answer): array {
            $this->calls[] = ['preview', $paths];

            return $result($answer);
        });
        $service->method('mend')->willReturnCallback(function (Book $book, array $files) use ($result, $answer): array {
            $this->calls[] = ['mend', $files];

            return $result($answer);
        });

        $controller = new ApiBookEditorProblemsController($service);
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
