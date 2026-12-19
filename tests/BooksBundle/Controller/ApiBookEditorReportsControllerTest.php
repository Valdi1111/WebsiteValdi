<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorReportsController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Api\EditorCssCleanupInput;
use App\BooksBundle\Service\Editor\BookReports;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validation;

/**
 * The routes of the reports (README §6.16) on top of BookReports (replaced here; BookReportsTest covers it): their
 * paths and methods, the answers passed through as JSON, a book of another library or without a session "not found",
 * a cleanup refused as a 422 with its reason, and the validation of the cleanup's body.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorReportsControllerTest extends TestCase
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
        $class = new \ReflectionClass(ApiBookEditorReportsController::class);
        $prefix = $class->getAttributes(Route::class)[0]->newInstance();
        $this->assertSame('/api/libraries/{library}/books/{book}/editor', $prefix->path);
        $this->assertSame('api_libraries_id_books_id_editor_reports_', $prefix->name);

        $routes = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                $routes[$method->getName()] = [$route->methods[0], $route->path, $route->name];
            }
        }
        $this->assertSame([
            'reports' => ['GET', '/reports', 'list'],
            'cssCleanupPreview' => ['POST', '/reports/css-cleanup/preview', 'css_cleanup_preview'],
            'cssCleanup' => ['POST', '/reports/css-cleanup', 'css_cleanup'],
        ], $routes);
    }

    public function testTheReportsOfTheBook(): void
    {
        $reports = ['links' => ['broken' => ['rows' => [], 'total' => 0, 'capped' => false]], 'files' => ['unused' => []], 'scripts' => []];

        $response = $this->controller(answer: $reports)->reports($this->book);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($reports, json_decode($response->getContent(), true));
        $this->assertSame([['reports']], $this->calls);
    }

    public function testTheCleanupPreviewAndTheCleanup(): void
    {
        $preview = ['files' => [['path' => 'OEBPS/a.css', 'etag' => sha1('a'), 'cleaned_etag' => sha1(''), 'original' => '.x {}', 'cleaned' => '', 'removed' => [['selector' => '.x', 'line' => 1]]]], 'skipped' => [], 'scripts' => []];
        $this->assertSame($preview, json_decode($this->controller(answer: $preview)->cssCleanupPreview($this->book)->getContent(), true));

        $files = [['path' => 'OEBPS/a.css', 'etag' => sha1('a'), 'cleaned_etag' => sha1('')]];
        $change = ['result' => ['cleaned' => [['path' => 'OEBPS/a.css', 'removed' => 1]], 'skipped' => []], 'changed' => [['path' => 'OEBPS/a.css', 'etag' => sha1('')]], 'state' => ['dirty' => true]];
        $response = $this->controller(answer: $change)->cssCleanup($this->book, new EditorCssCleanupInput($files));

        $this->assertSame($change, json_decode($response->getContent(), true));
        $this->assertSame([['preview'], ['cleanup', $files]], $this->calls);
    }

    public function testARefusedCleanupIsA422WithItsReason(): void
    {
        $response = $this->controller(throw: new EditorException('The unused rules cannot be removed while 1 page(s) cannot be read.'))->cssCleanupPreview($this->book);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('The unused rules cannot be removed while 1 page(s) cannot be read.', json_decode($response->getContent(), true)['detail']);
    }

    public function testTheCleanupBodyIsValidated(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $this->assertCount(0, $validator->validate(new EditorCssCleanupInput([['path' => 'OEBPS/a.css', 'etag' => sha1('a'), 'cleaned_etag' => sha1('')]])));
        $this->assertGreaterThan(0, count($validator->validate(new EditorCssCleanupInput([['path' => 'OEBPS/a.css', 'etag' => sha1('a')]]))), 'what the preview would write is needed');
        $this->assertGreaterThan(0, count($validator->validate(new EditorCssCleanupInput([['path' => 'OEBPS/a.css', 'etag' => sha1('a'), 'cleaned_etag' => 'x']]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorCssCleanupInput([]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorCssCleanupInput([['path' => 'OEBPS/a.css', 'etag' => 'not-a-sha1', 'cleaned_etag' => sha1('')]]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorCssCleanupInput([['path' => 'OEBPS/a.css']]))));
        $this->assertGreaterThan(0, count($validator->validate(new EditorCssCleanupInput([['path' => '', 'etag' => sha1('a'), 'cleaned_etag' => sha1('')]]))));
    }

    public function testABookOfAnotherLibraryOrWithoutASessionIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->controller()->reports($book));
        $this->assertSame([], $this->calls);
        $this->assertStatus(404, fn () => $this->controller(throw: new EditorNotFoundException('The book is not open in the editor.'))->reports($this->book));
    }

    private function controller(array $answer = [], ?\Throwable $throw = null): ApiBookEditorReportsController
    {
        $service = $this->createStub(BookReports::class);
        $result = function (array $call) use ($answer, $throw): array {
            $this->calls[] = $call;
            if ($throw !== null) {
                throw $throw;
            }

            return $answer;
        };
        $service->method('reports')->willReturnCallback(fn (): array => $result(['reports']));
        $service->method('cssCleanupPreview')->willReturnCallback(fn (): array => $result(['preview']));
        $service->method('cssCleanup')->willReturnCallback(fn (Book $book, array $files): array => $result(['cleanup', $files]));

        $controller = new ApiBookEditorReportsController($service);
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
