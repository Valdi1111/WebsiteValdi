<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Makes the images of the covers that are not there yet, of every library: the small ones of the lists, then the large
 * ones. The pages show no cover before it, and are told when it is there.
 *
 * The operations_async worker has other tasks: a run stops after a minute, and queues the next one.
 *
 * @phpstan-import-type Covers from CoverProgress
 */
class CoverWarmup
{
    private const int MAX_SECONDS = 60;
    /** Seconds between two updates for the pages, which then load their list again */
    private const int TELL_AFTER = 3;

    public function __construct(
        private readonly BookRepository         $bookRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheManager           $cacheManager,
        private readonly FilterService          $filterService,
        private readonly CoverProgress          $progress,
        private readonly BookUpdatePublisher    $publisher,
        private readonly MessageBusInterface    $bus,
        private readonly ClockInterface         $clock,
    ) {
    }

    /**
     * Queues it when a cover of these books is missing: call it once for all the books of a batch, after they are saved.
     * The one that waits or runs looks for them again by itself. Only these books are looked at: one whose cover cannot be
     * made does not start it each time another book is added.
     */
    public function start(Book ...$books): void
    {
        if (!$this->progress->isActive() && array_any($books, $this->isMissing(...))) {
            $this->progress->queue();
            $this->queue();
        }
    }

    /**
     * @return Covers its state
     */
    public function run(): array
    {
        $end = $this->clock->now()->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $run = $this->progress->start();
        $missing = $this->findMissing($run);
        $run = $this->progress->save(['total' => $run['processed'] + count($missing)] + $run);

        $made = $failed = [];
        $told = $this->clock->now();
        foreach ($missing as [$id, $filter]) {
            $now = $this->clock->now();
            if ($made !== [] && ($now >= $end || $now >= $told->modify(sprintf('+%d seconds', self::TELL_AFTER)))) {
                $this->publisher->covers(array_keys($made));
                $made = [];
                // After it: a hub that hangs takes seconds
                $told = $this->clock->now();
            }
            if ($now >= $end) {
                $this->queue();

                return $this->progress->save(['status' => 'queued'] + $run);
            }
            if (isset($failed[$id])) {
                // The large one comes from the same file
                --$run['total'];
                continue;
            }
            // The loader reads the book again: an admin may change its cover, or delete it, between its two images
            $this->entityManager->clear();
            try {
                $this->filterService->warmUpCache((string) $id, $filter);
                $made[$id] = true;
            } catch (\Exception $e) {
                $failed[$id] = true;
                $book = $this->bookRepository->find($id);
                if ($book === null) {
                    // Deleted meanwhile
                    --$run['total'];
                    continue;
                }
                $run['errors'][] = ['id' => $id, 'path' => (string) $book->getUrl(), 'library_id' => $book->getLibraryId(), 'shelf_id' => $book->getShelfId(), 'error' => $e->getMessage()];
            }
            ++$run['processed'];
            $this->progress->save($run);
        }
        if ($made !== []) {
            $this->publisher->covers(array_keys($made));
        }
        // What an admin did meanwhile, whose start() left it to this run
        if ($this->findMissing($run) !== []) {
            $this->queue();

            return $this->progress->save(['status' => 'queued'] + $run);
        }

        return $this->progress->save(['status' => 'completed'] + $run);
    }

    /**
     * @param Covers $run
     *
     * @return list<array{int, string}> the id of the book and the filter of each image that is not there, the small ones
     *                                  first; without the books that cannot be done, which are tried once
     */
    private function findMissing(array $run): array
    {
        $ids = array_diff($this->bookRepository->findIdsWithCover(), array_column($run['errors'], 'id'));
        $missing = [];
        foreach (BookMetadataNormalizer::FILTERS as $filter) {
            foreach ($ids as $id) {
                if (!$this->cacheManager->isStored((string) $id, $filter)) {
                    $missing[] = [$id, $filter];
                }
            }
        }

        return $missing;
    }

    private function isMissing(Book $book): bool
    {
        return $book->getBookMetadata()?->hasCover()
            && array_any(BookMetadataNormalizer::FILTERS, fn (string $filter): bool => !$this->cacheManager->isStored((string) $book->getId(), $filter));
    }

    private function queue(): void
    {
        $this->bus->dispatch(new RunCommandMessage('books:covers:warmup', throwOnFailure: false), [new TransportNamesStamp('operations_async')]);
    }
}
