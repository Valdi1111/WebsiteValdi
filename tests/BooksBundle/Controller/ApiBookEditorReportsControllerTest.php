<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorReportsController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Service\Editor\BookReports;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The routes of the reports (README §6.16) on top of BookReports (replaced here; BookReportsTest covers it): their
 * paths and methods, the answers passed through as JSON, a book of another library or without a session "not found".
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
        $this->assertSame(['reports' => ['GET', '/reports', 'list']], $routes);
    }

    public function testTheReportsOfTheBook(): void
    {
        $reports = ['links' => ['broken' => ['rows' => [], 'total' => 0, 'capped' => false]], 'files' => ['unused' => []], 'scripts' => []];

        $response = $this->controller(answer: $reports)->reports($this->book);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($reports, json_decode($response->getContent(), true));
        $this->assertSame([['reports']], $this->calls);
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
        $service->method('reports')->willReturnCallback(function () use ($answer, $throw): array {
            $this->calls[] = ['reports'];
            if ($throw !== null) {
                throw $throw;
            }

            return $answer;
        });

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
