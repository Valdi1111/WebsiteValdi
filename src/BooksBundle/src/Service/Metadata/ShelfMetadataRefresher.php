<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\BookWorkRunner;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Service\Metadata\MangaBakaClient;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Reads the series of the shelves again from RanobeDB and MangaBaka, on the worker, one shelf after the other. A shelf
 * without a match is looked for first, unless an admin removed its match.
 *
 * It is not a part of "Refresh metadata" of the books (MetadataRefresher): when MangaBaka cannot be reached the rest of
 * the shelves is dropped, and the books must not be.
 *
 * The library_async worker has other tasks: a run stops after a minute, and queues the next one.
 *
 * @phpstan-import-type Item from ShelfMetadataProgress
 */
class ShelfMetadataRefresher
{
    private const int MAX_SECONDS = 60;
    /** Seconds between two updates for the pages, which then load again */
    private const int TELL_AFTER = 3;

    public function __construct(
        private readonly ShelfMetadataProgress   $progress,
        private readonly ShelfRepository         $shelfRepository,
        private readonly ShelfMetadataRepository $metadataRepository,
        private readonly ShelfMatcher            $matcher,
        private readonly ShelfMetadataUpdater    $updater,
        private readonly BookWorkRunner          $runner,
        private readonly BookUpdatePublisher     $publisher,
        private readonly EntityManagerInterface  $entityManager,
        private readonly ClockInterface          $clock,
        private readonly ?LoggerInterface        $logger = null,
    ) {
    }

    /**
     * Queues a shelf, or the whole library without one. Not the shelves whose folder is gone.
     */
    public function start(Library $library, ?int $shelf = null, bool $replaceLocked = false): void
    {
        $this->add($library, $this->metadataRepository->findShelfIds($library, $shelf), $replaceLocked);
    }

    /**
     * Queues the shelves that were never looked for on MangaBaka.
     */
    public function startNew(Library $library): void
    {
        $this->add($library, $this->metadataRepository->findUntriedIds($library));
    }

    /**
     * Queues a shelf whose series on RanobeDB an admin changed.
     *
     * @param bool $sure the admin wrote which one it is
     */
    public function startAgain(Shelf $shelf, bool $sure): void
    {
        $this->add($shelf->getLibrary(), [(int) $shelf->getId()], sure: $sure ? $shelf->getRanobedbId() : null);
    }

    /**
     * It clears the entity manager: the library given is no longer managed after it.
     *
     * An error on one shelf keeps what it had and does not stop the others. When one of the two sites cannot be reached, or
     * MangaBaka asks to wait longer, the refresh fails.
     *
     * @return array<string, mixed>|null its state, null when nothing was queued
     */
    public function run(Library $library): ?array
    {
        $progress = $this->progress->of($library);
        $told = $this->clock->now();
        $end = $told->modify(sprintf('+%d seconds', self::MAX_SECONDS));
        $isTold = true;
        $error = null;
        $run = $progress->change(static fn (?array $run): ?array => in_array($run['status'] ?? null, ['queued', 'running'], true) ? ['status' => 'running'] + $run : null);

        // An error of the database closes the manager: the next run has a new one
        while ($run !== null && $run['work'] !== [] && $this->clock->now() < $end && $this->entityManager->isOpen()) {
            // Read again: it takes minutes, and an admin may change a shelf meanwhile
            $this->entityManager->clear();
            try {
                $result = $this->process((int) $library->getId(), $run['work'][0]);
            } catch (HttpClientException) {
                $error = 'MangaBaka cannot be reached: try again later.';
                break;
            } catch (MetadataException) {
                $error = 'RanobeDB cannot be reached: try again later.';
                break;
            }
            $run = $progress->change(static fn (?array $run): ?array => $run === null ? null : [
                'status' => count($run['work']) === 1 ? 'completed' : 'running',
                'processed' => $run['processed'] + 1,
                'errors' => [...$run['errors'], ...$result['errors']],
                'unmatched' => [...$run['unmatched'], ...$result['unmatched']],
                'work' => array_slice($run['work'], 1),
            ] + $run);
            $isTold = $this->clock->now() >= $told->modify(sprintf('+%d seconds', self::TELL_AFTER));
            if ($isTold) {
                $this->publisher->library($library);
                // After it: a hub that hangs takes seconds
                $told = $this->clock->now();
            }
        }
        if (!$isTold) {
            $this->publisher->library($library);
        }
        if ($error !== null) {
            return $progress->change(static fn (?array $run): ?array => $run === null ? null : ['status' => 'failed', 'error' => $error, 'work' => []] + $run);
        }
        if ($run !== null && $run['work'] !== []) {
            $this->runner->queue($progress);
            $run = $progress->change(static fn (?array $run): ?array => $run === null ? null : ['status' => 'queued'] + $run);
        }

        return $run;
    }

    /**
     * @param list<int> $shelves
     */
    private function add(Library $library, array $shelves, bool $replaceLocked = false, ?int $sure = null): void
    {
        if ($shelves !== []) {
            $this->runner->start($this->progress->of($library), array_map(static fn (int $id): array => ['shelf' => $id, 'replace_locked' => $replaceLocked, 'sure' => $sure], $shelves));
        }
    }

    /**
     * @param Item $item
     *
     * @return array{errors: list<array{path: string, library_id: int, shelf_id: int, error: string}>, unmatched: list<array{id: int, name: string}>}
     *
     * @throws HttpClientException when MangaBaka cannot be reached
     * @throws MetadataException   when RanobeDB cannot be reached
     */
    private function process(int $libraryId, array $item): array
    {
        $result = ['errors' => [], 'unmatched' => []];
        $shelf = $this->shelfRepository->find($item['shelf']);
        if ($shelf === null || $shelf->getLibraryId() !== $libraryId) {
            // Deleted since it was queued
            return $result;
        }
        $name = (string) $shelf->getName();

        try {
            if (!$this->refresh($shelf, $item)) {
                $result['unmatched'][] = ['id' => $item['shelf'], 'name' => $name];
            }

            return $result;
        } catch (HttpClientException|\UnexpectedValueException $e) {
            if (MangaBakaClient::isOutOfReach($e)) {
                throw $e;
            }
            $error = 'MangaBaka answered with an error.';
        } catch (MetadataException $e) {
            if ($e->getPrevious() instanceof TransportExceptionInterface) {
                throw $e;
            }
            $error = $e->getMessage();
        } catch (\Throwable $e) {
            // Another shelf can take the same name in this moment
            $this->logger?->error('The shelf {name} could not be saved: {error}', ['name' => $name, 'error' => $e->getMessage(), 'exception' => $e]);
            $error = 'It could not be saved: the reason is in the log of the site.';
        }
        $result['errors'][] = ['path' => $name, 'library_id' => $libraryId, 'shelf_id' => $item['shelf'], 'error' => $error];

        return $result;
    }

    /**
     * @param Item $item
     *
     * @return bool false when the shelf has no match
     */
    private function refresh(Shelf $shelf, array $item): bool
    {
        $series = $this->matcher->readSeries($shelf, $item['sure'] !== null && $item['sure'] === $shelf->getRanobedbId());
        if ($series === false) {
            return true;
        }
        $id = $shelf->getMangabakaId();
        if ($id === null && !$this->metadataRepository->find($item['shelf'])?->isMatchManual()) {
            $id = $this->matcher->find($shelf, $series);
        }
        if ($id === null) {
            return !$this->updater->leaveUnmatched($shelf, $series, $item['replace_locked']);
        }
        $this->updater->update($shelf, $id, $series, $item['replace_locked']);

        return true;
    }
}
