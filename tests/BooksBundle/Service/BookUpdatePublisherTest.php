<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Service\BookUpdatePublisher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * The Mercure updates of the books: private, on the topic of the site, with the library and the shelf of the book, which
 * tell each page whether it shows it, or with the books whose covers were made.
 */
class BookUpdatePublisherTest extends TestCase
{
    /** @var list<Update> */
    private array $updates = [];

    private function publisher(): BookUpdatePublisher
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->updates[] = $update;

            return 'urn:uuid:test';
        });

        return new BookUpdatePublisher($hub);
    }

    private function book(?int $shelfId = null): Book
    {
        $library = new Library();
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        $book = (new Book())->setUrl('/Saga/Vol 1.epub')->setLibrary($library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);
        if ($shelfId !== null) {
            $shelf = new Shelf();
            (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, $shelfId);
            $book->setShelf($shelf);
        }

        return $book;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertPublished(array $data): void
    {
        $this->assertCount(1, $this->updates);
        $this->assertSame(['https://books.valdi.ovh/libraries'], $this->updates[0]->getTopics());
        $this->assertTrue($this->updates[0]->isPrivate());
        $this->assertSame($data, json_decode($this->updates[0]->getData(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testAnAddedBook(): void
    {
        $this->publisher()->publish($this->book(5), BookUpdatePublisher::ADD);

        $this->assertPublished(['action' => 'book:add', 'book' => ['id' => 7, 'library_id' => 3, 'shelf_id' => 5]]);
    }

    public function testABookWithoutShelf(): void
    {
        $this->publisher()->publish($this->book(), BookUpdatePublisher::RECREATE);

        $this->assertPublished(['action' => 'book:recreate', 'book' => ['id' => 7, 'library_id' => 3, 'shelf_id' => null]]);
    }

    public function testABookInNoLibraryIsOnNoPage(): void
    {
        $this->publisher()->publish($this->book(5)->setLibrary(null), BookUpdatePublisher::RECREATE);

        $this->assertSame([], $this->updates);
    }

    public function testARemovedBook(): void
    {
        // After the flush the entity has lost its id: the caller passes it
        $book = $this->book(5);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, null);

        $this->publisher()->publish($book, BookUpdatePublisher::REMOVE, 7);

        $this->assertPublished(['action' => 'book:remove', 'book' => ['id' => 7, 'library_id' => 3, 'shelf_id' => 5]]);
    }

    public function testManyChangesOfALibrary(): void
    {
        $this->publisher()->library($this->book()->getLibrary());

        $this->assertPublished(['action' => 'library', 'library' => 3]);
    }

    public function testTheCoversThatWereMade(): void
    {
        $this->publisher()->covers([7, 9]);

        $this->assertPublished(['action' => 'covers', 'books' => [7, 9]]);
    }

    public function testAHubThatFailsNeverFailsTheChange(): void
    {
        // The book is already saved: the request (or the metadata command) must not answer an error for the update
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willThrowException(new \RuntimeException('Failed to send an update.'));
        $logger = new BufferingLogger();

        new BookUpdatePublisher($hub, $logger)->publish($this->book(3), BookUpdatePublisher::ADD);

        [[$level, $message, $context]] = $logger->cleanLogs();
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('could not be published', $message);
        $this->assertSame(7, $context['book']['id']);
    }
}
