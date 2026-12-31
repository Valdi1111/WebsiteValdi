<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Channel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Tells the open library pages that a book was added, re-read or removed, that many books or shelves of a library changed
 * together, and which covers were made (private Mercure updates on Channel::EVERY_LIBRARY). A book in no library is on no
 * page. The pages read their list again: an update has only the ids, since the cover of a book that was just added or read
 * again is not made yet.
 *
 * Called after the change is saved: a hub that is down or slow (its HTTP client gives up after a few seconds) is logged and
 * never fails the request or the command, whose change is already in the database.
 */
class BookUpdatePublisher
{
    public const string ADD = 'book:add';
    public const string RECREATE = 'book:recreate';
    public const string REMOVE = 'book:remove';
    public const string COVERS = 'covers';
    public const string LIBRARY = 'library';

    public function __construct(
        // Short timeouts: a hub that hangs must not hold the request (see the CoreBundle Mercure README)
        private readonly HubInterface     $hub,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param int|null $bookId the id for a removed book, which the entity no longer has after the flush
     */
    public function publish(Book $book, string $action, ?int $bookId = null): void
    {
        if ($book->getLibraryId() !== null) {
            $this->send($action, ['book' => ['id' => $bookId ?? $book->getId(), 'library_id' => $book->getLibraryId(), 'shelf_id' => $book->getShelfId()]]);
        }
    }

    /**
     * One update for all the pages of a library, whatever the number of its books and shelves that changed.
     */
    public function library(Library $library): void
    {
        $this->send(self::LIBRARY, ['library' => $library->getId()]);
    }

    /**
     * @param list<int> $books the ones with a cover, small or large, that was not there before
     */
    public function covers(array $books): void
    {
        $this->send(self::COVERS, ['books' => $books]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function send(string $action, array $data): void
    {
        try {
            $this->hub->publish(new Update(Channel::EVERY_LIBRARY, json_encode(['action' => $action] + $data, JSON_THROW_ON_ERROR), true));
        } catch (\Throwable $e) {
            $this->logger?->warning('The Mercure update {action} could not be published: {error}', ['action' => $action, 'error' => $e->getMessage()] + $data);
        }
    }
}
