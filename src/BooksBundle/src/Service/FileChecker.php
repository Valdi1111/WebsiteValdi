<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Repository\BookRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Check files": looks for the file of every book and for the folder of every shelf of a library, and saves which ones are
 * missing. The rows of the missing ones stay, for when their files come back or an admin relinks them.
 */
class FileChecker
{
    public function __construct(
        private readonly BookRepository         $bookRepository,
        private readonly BookFileLocator        $locator,
        private readonly BookUpdatePublisher    $publisher,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * It writes only what changed, and tells the open pages when something did.
     *
     * @return list<int> the ids of the books whose file is missing
     *
     * @throws LibraryUnavailableException when the folder of the library cannot be reached: nothing changes then
     */
    public function check(Library $library): array
    {
        $books = $this->bookRepository->getFilePaths($library);
        $missing = $this->locator->findMissing($library, $books);
        $known = array_column(array_filter($books, static fn (array $book): bool => $book['missing']), 'id');
        $gone = array_values(array_diff($missing, $known));
        $back = array_values(array_diff($known, $missing));
        // All of them before the first write: the disk can go meanwhile
        $shelves = array_values(array_filter(
            $library->getShelves()->toArray(),
            fn (Shelf $shelf): bool => $shelf->isMissing() === $this->locator->hasFolder($library, (string) $shelf->getPath()),
        ));
        if ($gone === [] && $back === [] && $shelves === []) {
            return $missing;
        }

        $this->bookRepository->setMissing($gone, true);
        $this->bookRepository->setMissing($back, false);
        foreach ($shelves as $shelf) {
            $shelf->setMissing(!$shelf->isMissing());
        }
        $this->entityManager->flush();
        $this->publisher->library($library);

        return $missing;
    }
}
