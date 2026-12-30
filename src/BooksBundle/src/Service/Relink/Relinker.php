<?php

namespace App\BooksBundle\Service\Relink;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\RelinkException;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Service\BookAddProgress;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\MetadataRefresher;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FileAttributes;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * Gives the row of a book whose file is gone to the file that took its place, so what hangs on the row stays: its address,
 * the positions, the bookmarks and the notes of every user.
 */
class Relinker
{
    /** Length of the column of Book::$url, in characters */
    public const int MAX_PATH_LENGTH = 255;

    public function __construct(
        private readonly BookFileLocator        $locator,
        private readonly BookAddProgress        $addProgress,
        private readonly BookEditor             $editor,
        private readonly MetadataRefresher      $refresher,
        private readonly BookUpdatePublisher    $publisher,
        private readonly CacheManager           $cacheManager,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The .epub files that a book can be: the ones "Add books" finds, without the ones it refuses for their path.
     *
     * @return list<string> sorted, in the form of Book::$url
     */
    public function findFiles(Library $library, string $folder = '/'): array
    {
        $paths = array_map(static fn (FileAttributes $file): string => '/' . ltrim($file->path(), '/'), $this->locator->findEpubs($library, $folder));
        sort($paths, SORT_STRING);

        return array_values(array_filter($paths, static fn (string $path): bool => mb_strlen($path) <= self::MAX_PATH_LENGTH));
    }

    /**
     * Each book takes its new file, and its metadata and cover are read again by the worker (MetadataRefresher). A book that
     * was already added for that file goes, and what the users have in it passes to the one that stays.
     *
     * @param list<array{Book, string, ?Book}> $links the book that is gone, the path of its file now, and the book that was
     *                                                added for that file
     * @param ?Shelf                           $shelf the one of the books from now on
     * @param ?\Closure(): void                $more  what else changes in the same transaction
     *
     * @throws RelinkException when a book that would go has changes in the EPUB editor that are not saved, or "Add books"
     *                         is running: nothing is relinked then
     */
    public function relink(Library $library, array $links, ?Shelf $shelf, ?\Closure $more = null): void
    {
        if ($this->addProgress->of($library)->isActive()) {
            // It would add a file once more: it looks for a book with the path, then takes seconds to read the file
            throw RelinkException::conflict('“Add books” is running in this library: try again when it is over.');
        }
        $dropped = [];
        foreach ($links as [$gone, , $other]) {
            if ($other !== null && !$this->editor->close($other)) {
                throw RelinkException::conflict(sprintf('“%s” has changes in the EPUB editor that are not saved: save or discard them first.', $other->getBookMetadata()?->getTitle() ?? $other->getUrl()));
            }
            // It is a copy of the old file. One with changes stays: the editor says that the file is another one
            $this->editor->close($gone);
            if ($other !== null) {
                $dropped[] = (int) $other->getId();
            }
        }

        $this->entityManager->wrapInTransaction(function () use ($links, $shelf, $more): void {
            foreach ($links as [$gone, $path, $other]) {
                if ($other !== null) {
                    $this->merge($gone, $other);
                }
                $gone->setUrl($path)->setShelf($shelf)->setMissing(false);
            }
            $more?->__invoke();
        });

        foreach ($dropped as $id) {
            $this->cacheManager->remove((string) $id, BookMetadataNormalizer::FILTERS);
        }
        if ($links !== []) {
            $this->refresher->start($library, array_map(static fn (array $link): int => (int) $link[0]->getId(), $links), null);
        }
        $this->publisher->library($library);
    }

    /**
     * Where a user has a position in both books, the one in the file that is there counts, unless it is at the very start:
     * "Add books" makes such a row for the admin who adds a book, and the reader for who only opens it. The fraction is
     * where the page ends, so it is not 0 there. "Mark as read" saves only the fraction.
     */
    private function merge(Book $gone, Book $other): void
    {
        foreach ($other->getBookProgresses() as $row) {
            $own = array_find($gone->getBookProgresses()->toArray(), static fn (BookProgress $progress): bool => $progress->getUser() === $row->getUser());
            if ($own === null) {
                $gone->addBookProgress(new BookProgress()->setUser($row->getUser())->copyFrom($row));
            } elseif ($row->getCurrent() > 0 || $row->getFraction() >= 1) {
                $own->copyFrom($row);
            }
        }
        foreach ($other->getBookBookmarks()->toArray() as $bookmark) {
            $other->removeBookBookmark($bookmark);
            $gone->addBookBookmark($bookmark);
        }
        foreach ($other->getBookNotes()->toArray() as $note) {
            $other->removeBookNote($note);
            $gone->addBookNote($note);
        }
        // With its metadata and its positions
        $this->entityManager->remove($other);
    }
}
