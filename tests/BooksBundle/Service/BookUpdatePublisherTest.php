<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Service\BookUpdatePublisher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The Mercure update sent when a book is added, re-read or removed: private, on "All books" of its library plus the
 * topic of its shelf (or "Not in shelves" of that library), with the book as the library lists show it; a removed book is only its id.
 */
class BookUpdatePublisherTest extends TestCase
{
    /** @var list<Update> */
    private array $updates = [];

    /** @var list<array{mixed, ?string, array<string, mixed>}> arguments of NormalizerInterface::normalize() */
    private array $normalized = [];

    private function publisher(): BookUpdatePublisher
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->updates[] = $update;

            return 'urn:uuid:test';
        });
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturnCallback(function (mixed $data, ?string $format = null, array $context = []): array {
            $this->normalized[] = [$data, $format, $context];

            return ['id' => $data->getId(), 'url' => $data->getUrl()];
        });

        return new BookUpdatePublisher($hub, $normalizer);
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

    public function testAnAddedBookGoesToItsShelfAndToAllBooks(): void
    {
        $book = $this->book(5);

        $this->publisher()->publish($book, BookUpdatePublisher::ADD);

        $this->assertCount(1, $this->updates);
        $update = $this->updates[0];
        $this->assertSame(['https://books.valdi.ovh/libraries/3/shelves/5', 'https://books.valdi.ovh/libraries/3/all', 'https://books.valdi.ovh/libraries'], $update->getTopics());
        $this->assertTrue($update->isPrivate());
        $this->assertSame(['action' => 'book:add', 'book' => ['id' => 7, 'url' => '/Saga/Vol 1.epub']], json_decode($update->getData(), true, 512, JSON_THROW_ON_ERROR));

        $this->assertCount(1, $this->normalized);
        $this->assertSame($book, $this->normalized[0][0]);
        $this->assertSame(['book:list'], $this->normalized[0][2]['groups'] ?? null);
        $this->assertSame(BookMetadataNormalizer::FILTER_THUMB, $this->normalized[0][2][BookMetadataNormalizer::FILTER_TYPE] ?? null);
    }

    public function testABookWithoutShelfGoesToNotInShelves(): void
    {
        $this->publisher()->publish($this->book(), BookUpdatePublisher::RECREATE);

        $this->assertSame(['https://books.valdi.ovh/libraries/3/not-in-shelves', 'https://books.valdi.ovh/libraries/3/all', 'https://books.valdi.ovh/libraries'], $this->updates[0]->getTopics());
        $this->assertTrue($this->updates[0]->isPrivate());
        $this->assertSame('book:recreate', json_decode($this->updates[0]->getData(), true, 512, JSON_THROW_ON_ERROR)['action']);
    }

    public function testABookInNoLibraryIsOnNoPage(): void
    {
        $this->publisher()->publish($this->book(5)->setLibrary(null), BookUpdatePublisher::RECREATE);

        $this->assertSame([], $this->updates);
    }

    public function testARemovedBookIsOnlyItsId(): void
    {
        // After the flush the entity has lost its id: the caller passes it
        $book = $this->book(5);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, null);

        $this->publisher()->publish($book, BookUpdatePublisher::REMOVE, 7);

        $this->assertSame(['action' => 'book:remove', 'book' => ['id' => 7]], json_decode($this->updates[0]->getData(), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(['https://books.valdi.ovh/libraries/3/shelves/5', 'https://books.valdi.ovh/libraries/3/all', 'https://books.valdi.ovh/libraries'], $this->updates[0]->getTopics());
        $this->assertSame([], $this->normalized, 'A removed book is not normalized');
    }

    public function testAHubThatFailsNeverFailsTheChange(): void
    {
        // The book is already saved: the request (or the metadata command) must not answer an error for the update
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willThrowException(new \RuntimeException('Failed to send an update.'));
        $normalizer = $this->createStub(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn([]);
        $logger = new BufferingLogger();

        new BookUpdatePublisher($hub, $normalizer, $logger)->publish($this->book(3), BookUpdatePublisher::ADD);

        [[$level, $message, $context]] = $logger->cleanLogs();
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('could not be published', $message);
        $this->assertSame(7, $context['book']);
    }

    public function testARemovedBookFallsBackToTheIdOfTheEntity(): void
    {
        $this->publisher()->publish($this->book(), BookUpdatePublisher::REMOVE);

        $this->assertSame(['id' => 7], json_decode($this->updates[0]->getData(), true, 512, JSON_THROW_ON_ERROR)['book']);
    }
}
