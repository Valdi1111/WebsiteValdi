<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\SortedSeries;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Reads the series of every shelf of a library with their volumes, one shelf after the other, and tells its progress
 * (ReleaseCheckProgress).
 *
 * @phpstan-import-type Check from ReleaseCheckProgress
 */
class ReleaseChecker
{
    public function __construct(
        private readonly ShelfRepository        $shelfRepository,
        private readonly BookRepository         $bookRepository,
        private readonly ShelfReleaseUpdater    $updater,
        private readonly ShelfSeriesSorter      $sorter,
        private readonly ReleaseCheckProgress   $progress,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * An error on one series does not stop the others; when RanobeDB cannot be reached the check fails.
     *
     * @return Check
     */
    public function check(Library $library): array
    {
        $ids = array_map(static fn (Shelf $shelf): ?int => $shelf->getId(), $this->shelfRepository->findBy(['library' => $library->getId()], ['name' => 'ASC']));
        $progress = $this->progress->of($library);
        $check = $progress->save(['total' => count($ids)] + $progress->start());

        foreach ($ids as $id) {
            // Read again: it takes minutes, and an admin may edit or delete a shelf meanwhile
            $this->entityManager->clear();
            $shelf = $this->shelfRepository->find($id);
            if ($shelf !== null) {
                $item = ['id' => $id, 'name' => $shelf->getName()];
                try {
                    $reading = $this->updater->refresh($shelf);
                    if ($reading !== false) {
                        if ($reading->main === null) {
                            $check['unlinked'][] = $item;
                        }
                        if ($reading->hasErrors) {
                            $check['errors'][] = $item;
                        }
                    }
                } catch (TransportExceptionInterface) {
                    return $progress->save(['status' => 'failed', 'error' => 'RanobeDB cannot be reached: try again later.'] + $check);
                } catch (HttpClientException) {
                    $check['errors'][] = $item;
                }
                if ($this->hasNewVolumes($shelf)) {
                    ++$check['with_new'];
                }
            }
            ++$check['processed'];
            $progress->save($check);
        }

        return $progress->save(['status' => 'completed'] + $check);
    }

    private function hasNewVolumes(Shelf $shelf): bool
    {
        $books = array_map(static fn (Book $book): array => [
            'id' => (int) $book->getId(),
            'title' => $book->getBookMetadata()?->getTitle(),
            'url' => (string) $book->getUrl(),
        ], $this->bookRepository->findByShelf($shelf));

        return array_any($this->sorter->sort($shelf, $books), static fn (SortedSeries $series): bool => $series->newVolumes !== []);
    }
}
