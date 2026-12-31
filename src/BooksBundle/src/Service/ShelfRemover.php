<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Metadata\CoverStore;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * "Delete" of a shelf. Its books stay in the library, in no shelf. Only when its folder is gone from the disk do the ones
 * without file go with it, with what the users have in them, as a series of the manga.
 */
class ShelfRemover
{
    public function __construct(
        private readonly BookFileLocator        $locator,
        private readonly BookRepository         $bookRepository,
        private readonly BookEditor             $editor,
        private readonly CacheManager           $cacheManager,
        private readonly BookUpdatePublisher    $publisher,
        private readonly CoverStore             $covers,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LibraryUnavailableException when the shelf is missing, and the library cannot be reached to look at it again
     */
    public function remove(Shelf $shelf): void
    {
        $ids = $shelf->isMissing() ? $this->findGone($shelf) : [];
        foreach ($this->bookRepository->findByShelf($shelf) as $book) {
            if (in_array($book->getId(), $ids, true)) {
                $this->entityManager->remove($book);
            }
        }
        $id = (int) $shelf->getId();
        $this->entityManager->remove($shelf);
        $this->entityManager->flush();
        $this->covers->clean("shelves/$id");

        foreach ($ids as $id) {
            $this->cacheManager->remove((string) $id, BookMetadataNormalizer::FILTERS);
            $this->editor->removeWorkingCopy($id);
        }
        if ($ids !== []) {
            $this->publisher->library($shelf->getLibrary());
        }
    }

    /**
     * The saved state can be old: a folder that came back has its files.
     *
     * @return list<int> the ids of its books without file, none when its folder is there
     */
    private function findGone(Shelf $shelf): array
    {
        $library = $shelf->getLibrary();
        if ($this->locator->hasFolder($library, (string) $shelf->getPath())) {
            return [];
        }
        $books = array_map(static fn (Book $book): array => ['id' => (int) $book->getId(), 'url' => (string) $book->getUrl()], $this->bookRepository->findByShelf($shelf));

        return $this->locator->findMissing($library, $books);
    }
}
