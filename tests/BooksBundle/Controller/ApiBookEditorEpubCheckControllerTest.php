<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorEpubCheckController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubCheckUnavailableException;
use App\BooksBundle\Service\Editor\EpubCheck\BookEpubChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The EPUBCheck routes on top of BookEpubChecker (replaced here; BookEpubCheckerTest covers it): a start answers 202
 * with the queued run, the status 200; a book of another library or without a working copy is 404, EPUBCheck not
 * installed is 422 with the reason the page shows.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorEpubCheckControllerTest extends TestCase
{
    private const array QUEUED = ['available' => true, 'status' => 'queued', 'queued_at' => '2026-12-12T21:00:00+01:00'];

    private Library $library;
    private Book $book;

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->library = (new Library())->setName('Test')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, 3);
        $this->book = (new Book())->setUrl('/Book.epub')->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, 5);
    }

    public function testAStartIsAcceptedWithTheQueuedRun(): void
    {
        $response = $this->controller()->start($this->book);

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame(self::QUEUED, json_decode($response->getContent(), true));
        $this->assertSame(['start'], $this->calls);
    }

    public function testTheStatusAnswersTheRun(): void
    {
        $response = $this->controller()->status($this->book);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::QUEUED, json_decode($response->getContent(), true));
        $this->assertSame(['status'], $this->calls);
    }

    public function testWithoutEpubCheckTheStartIsA422WithItsReasonInTheBody(): void
    {
        // In the body itself: without debug, Symfony's error answer would only say "Unprocessable Content"
        $response = $this->controller(new EpubCheckUnavailableException('EPUBCheck is not installed on the server.'))->start($this->book);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['title' => 'Unprocessable Content', 'status' => 422, 'detail' => 'EPUBCheck is not installed on the server.'], json_decode($response->getContent(), true));
    }

    public function testABookNotOpenInTheEditorIsA404(): void
    {
        $this->assertStatus(404, fn () => $this->controller(new EditorNotFoundException('The book is not open in the editor.'))->status($this->book));
        $this->assertStatus(404, fn () => $this->controller(new EditorNotFoundException('The book is not open in the editor.'))->start($this->book));
    }

    public function testABookOfAnotherLibraryIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->controller()->start($book));
        $this->assertStatus(404, fn () => $this->controller()->status($book));
        $this->assertSame([], $this->calls);
    }

    private function controller(?\Throwable $throw = null): ApiBookEditorEpubCheckController
    {
        $checker = $this->createStub(BookEpubChecker::class);
        foreach (['start', 'status'] as $method) {
            $checker->method($method)->willReturnCallback(function () use ($method, $throw): array {
                $this->calls[] = $method;
                if ($throw !== null) {
                    throw $throw;
                }

                return self::QUEUED;
            });
        }
        $controller = new ApiBookEditorEpubCheckController($checker);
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
