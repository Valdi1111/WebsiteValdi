<?php

namespace App\BooksBundle\Service\Relink;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\RelinkException;
use App\BooksBundle\Model\BookFileStatus;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookFileLocator;

/**
 * "Relink" of the admins, for a book whose file was renamed or moved: it goes on with the file that an admin says it is now
 * (Relinker).
 */
class BookRelinker
{
    public function __construct(
        private readonly BookFileLocator $locator,
        private readonly BookRepository  $bookRepository,
        private readonly ShelfRepository $shelfRepository,
        private readonly Relinker        $relinker,
    ) {
    }

    /**
     * The .epub files of the library, registered as a book or not. First the books with the same identifier, then the files
     * with the same name, then the files that are not registered and the other books, each by how similar their names are.
     * No file is opened: the identifier is known only for the books.
     *
     * @return list<array{id: int|string, title: string, path: string}> `id`: of the book, or the path of a file that is not
     *                                                                  registered (RelinkInput)
     *
     * @throws RelinkException when the file is there, or the library cannot be reached
     */
    public function candidates(Book $gone): array
    {
        $library = $this->libraryOf($gone);
        $books = array_column($this->bookRepository->getRelinkKeys($library), null, 'url');
        $identifier = (string) $gone->getBookMetadata()?->getIdentifier();
        $name = self::nameOf((string) $gone->getUrl());

        $candidates = $ranks = [];
        foreach ($this->relinker->findFiles($library) as $path) {
            $book = $books[$path] ?? null;
            $otherName = self::nameOf($path);
            similar_text(mb_strtolower($name), mb_strtolower($otherName), $similarity);
            $ranks[] = [$identifier !== '' && $identifier === ($book['identifier'] ?? null), $name === $otherName, $book === null, $similarity];
            $candidates[] = ['id' => $book['id'] ?? $path, 'title' => ($book['title'] ?? '') ?: $otherName, 'path' => $path];
        }
        // Stable: by path among the same ones
        uasort($ranks, static fn (array $a, array $b): int => $b <=> $a);

        return array_map(static fn (int $index): array => $candidates[$index], array_keys($ranks));
    }

    /**
     * @param int|string $target see RelinkInput
     *
     * @throws RelinkException when the file of the book is there, or the target cannot be its file
     */
    public function relink(Book $gone, int|string $target): void
    {
        $library = $this->libraryOf($gone);
        $other = null;
        if (is_int($target)) {
            $other = $this->bookRepository->find($target);
            if ($other === null || $other->getLibrary() !== $library || $this->locator->status($other) !== BookFileStatus::Available) {
                throw RelinkException::notFound('The book to relink it to was not found in this library, or its file is gone too.');
            }
            $path = (string) $other->getUrl();
        } else {
            $path = $this->findFile($library, $target);
            if ($this->bookRepository->findByPath($library, $path) !== null) {
                throw RelinkException::conflict('This file is another book of the library now: open the list again to choose that book.');
            }
        }

        $this->relinker->relink($library, [[$gone, $path, $other]], $this->shelfRepository->findOfFile($library, $path));
    }

    private function findFile(Library $library, string $path): string
    {
        try {
            $path = $this->locator->normalize($path);
            $this->locator->locate($library, $path);
        } catch (BookFileNotFoundException|InvalidBookPathException) {
            $path = '';
        }
        if (!str_ends_with(strtolower($path), '.epub') || mb_strlen($path) > Relinker::MAX_PATH_LENGTH) {
            throw RelinkException::notFound('The file to relink it to was not found among the EPUB files of the library.');
        }

        return $path;
    }

    private function libraryOf(Book $gone): Library
    {
        return match ($this->locator->status($gone)) {
            BookFileStatus::Available => throw RelinkException::onDisk(),
            BookFileStatus::LibraryUnavailable => throw RelinkException::unavailable(),
            BookFileStatus::Missing => $gone->getLibrary(),
        };
    }

    private static function nameOf(string $path): string
    {
        return substr($path, strrpos($path, '/') + 1);
    }
}
