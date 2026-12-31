<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Queues and does the operations that read a list of books from their files (MetadataRefresher, BookAdder), one book
 * after the other. An error on one book does not stop the others.
 *
 * The library_async worker has other tasks: a run stops after a minute, and queues the next one.
 *
 * @phpstan-import-type Work from BookWorkProgress
 */
class BookWorkRunner
{
    private const int MAX_SECONDS = 60;
    /** Seconds between two updates for the pages, which then load their list again */
    private const int TELL_AFTER = 3;

    public function __construct(
        private readonly BookMetadataUpdater    $metadataUpdater,
        private readonly BookUpdatePublisher    $publisher,
        private readonly CoverWarmup            $covers,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface    $bus,
        private readonly ClockInterface         $clock,
        private readonly ?LoggerInterface       $logger = null,
    ) {
    }

    /**
     * Queues a run, or adds to the list of the one that waits or goes on.
     *
     * @template Item
     *
     * @param BookWorkProgress<Item> $progress
     * @param list<Item>             $work
     *
     * @return array<string, mixed> its state without the list, for the API
     */
    public function start(BookWorkProgress $progress, array $work): array
    {
        $run = $progress->change(function (?array $run) use ($progress, $work): array {
            if (!in_array($run['status'] ?? null, ['queued', 'running'], true)) {
                $run = $progress->queue();
                if ($work === []) {
                    return ['status' => 'completed'] + $run;
                }
                $this->queue($progress);
            }
            $new = array_values(array_filter($work, static fn (mixed $item): bool => !in_array($item, $run['work'], true)));

            return ['work' => [...$run['work'], ...$new], 'total' => $run['total'] + count($new)] + $run;
        });

        return array_diff_key($run ?? [], ['work' => true]);
    }

    /**
     * It clears the entity manager before each item: the entities loaded before it are no longer managed.
     *
     * @template Item
     *
     * @param BookWorkProgress<Item> $progress
     * @param string                 $action what the pages are told of the books that are done (BookUpdatePublisher)
     * @param \Closure(Item): (Book|array{path: string, library_id: ?int, shelf_id: ?int, error: string}|null) $do gives
     *        the book that is done, why it cannot be, or null for an item that is left out
     *
     * @return Work|null its state, null when nothing was queued
     */
    public function run(BookWorkProgress $progress, string $action, \Closure $do): ?array
    {
        $told = $this->clock->now();
        $end = $told->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $done = $untold = [];
        $run = $progress->change(static fn (?array $run): ?array => in_array($run['status'] ?? null, ['queued', 'running'], true) ? ['status' => 'running'] + $run : null);

        // An error of the database closes the manager: the next run has a new one
        while ($run !== null && $run['work'] !== [] && $this->clock->now() < $end && $this->entityManager->isOpen()) {
            // Read again: it takes minutes, and an admin may change a book meanwhile
            $this->entityManager->clear();
            $result = $do($run['work'][0]);
            $run = $progress->change(static fn (?array $run): ?array => $run === null ? null : [
                'status' => count($run['work']) === 1 ? 'completed' : 'running',
                'processed' => $run['processed'] + ($result === null ? 0 : 1),
                'total' => $run['total'] - ($result === null ? 1 : 0),
                'errors' => is_array($result) ? [...$run['errors'], $result] : $run['errors'],
                'work' => array_slice($run['work'], 1),
            ] + $run);
            if ($result instanceof Book) {
                $done[] = $result;
                // One for each shelf: a page only looks at the library and the shelf of an update
                $untold[$result->getShelfId() ?? 0] = $result;
            }
            if ($this->clock->now() >= $told->modify(sprintf('+%d seconds', self::TELL_AFTER))) {
                $this->tell($untold, $action);
                $untold = [];
                // After it: a hub that hangs takes seconds
                $told = $this->clock->now();
            }
        }
        $this->tell($untold, $action);
        // Before the next run, so that the pages have them back sooner
        $this->covers->start(...$done);
        if ($run !== null && $run['work'] !== []) {
            $this->queue($progress);
            $run = $progress->change(static fn (?array $run): ?array => $run === null ? null : ['status' => 'queued'] + $run);
        }

        return $run;
    }

    /**
     * Reads the metadata and the cover of a book from its file, and saves it. The images of its cover are removed, to be
     * made again.
     *
     * @return string|null why it cannot be done
     */
    public function read(Book $book): ?string
    {
        try {
            $this->metadataUpdater->update($book, refreshCover: true);
            $this->entityManager->persist($book);
            $this->entityManager->flush();

            return null;
        } catch (LibraryUnavailableException) {
            return 'The folder of the library cannot be reached: its disk may not be mounted.';
        } catch (BookFileNotFoundException) {
            return 'The file is not in the library any more: it was moved, renamed or deleted.';
        } catch (InvalidBookPathException $e) {
            return $e->getMessage();
        } catch (EpubReadException $e) {
            return 'The file is not a readable EPUB: ' . $e->getMessage();
        } catch (\Throwable $e) {
            $this->logger?->error('The book {path} could not be saved: {error}', ['path' => $book->getUrl(), 'error' => $e->getMessage(), 'exception' => $e]);

            return 'It could not be saved: the reason is in the log of the site.';
        }
    }

    /**
     * @param array<int, Book> $books
     */
    private function tell(array $books, string $action): void
    {
        foreach ($books as $book) {
            $this->publisher->publish($book, $action);
        }
    }

    /**
     * @param BookWorkProgress<mixed> $progress
     */
    private function queue(BookWorkProgress $progress): void
    {
        // Not tried again by the queue: a run that failed is in the panel, and the page starts a new one
        $this->bus->dispatch(new RunCommandMessage($progress->command(), throwOnFailure: false), [new TransportNamesStamp('library_async')]);
    }
}
