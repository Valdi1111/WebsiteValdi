<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\UserRepository;

/**
 * "Add books": registers .epub files of a library, on the worker (BookWorkRunner). A book gets the metadata and the
 * cover read from its file, and the shelf of its first folder when there is one.
 *
 * @phpstan-import-type Work from BookWorkProgress
 */
class BookAdder
{
    public function __construct(
        private readonly BookAddProgress   $progress,
        private readonly BookFileLocator   $locator,
        private readonly LibraryRepository $libraryRepository,
        private readonly BookRepository    $bookRepository,
        private readonly ShelfRepository   $shelfRepository,
        private readonly UserRepository    $userRepository,
        private readonly BookWorkRunner    $runner,
    ) {
    }

    /**
     * @param list<string> $files paths in the library
     * @param User         $user  who asks for them, and gets a progress in them
     *
     * @return array<string, mixed> its state without the list, for the API
     *
     * @throws InvalidBookPathException when one of the paths could leave the library: nothing is queued then
     */
    public function start(Library $library, array $files, User $user): array
    {
        $paths = array_values(array_unique(array_map($this->locator->normalize(...), $files)));

        return $this->runner->start($this->progress->of($library), array_map(static fn (string $path): array => ['path' => $path, 'user' => (int) $user->getId()], $paths));
    }

    /**
     * @return Work|null its state, null when nothing was queued
     */
    public function run(Library $library): ?array
    {
        $libraryId = (int) $library->getId();

        return $this->runner->run($this->progress->of($library), BookUpdatePublisher::ADD, function (array $item) use ($libraryId): Book|array|null {
            $library = $this->libraryRepository->find($libraryId);
            if ($library === null) {
                // Deleted since it was queued
                return null;
            }
            ['path' => $path, 'user' => $userId] = $item;
            $book = new Book()->setUrl($path)->setLibrary($library)->setShelf($this->findShelf($library, $path));
            $user = $this->userRepository->find($userId);
            if ($user !== null) {
                $book->addBookProgress(new BookProgress()->setUser($user));
            }
            $error = match (true) {
                // The column has no room for it, and an error of the database ends the run
                mb_strlen($path) > 255 => 'The path is longer than 255 characters.',
                $this->bookRepository->findOneBy(['library' => $library, 'url' => $path]) !== null => 'This file is already in the library.',
                default => $this->runner->read($book),
            };

            return $error === null ? $book : ['path' => $path, 'library_id' => null, 'shelf_id' => null, 'error' => $error];
        });
    }

    private function findShelf(Library $library, string $path): ?Shelf
    {
        $folders = explode('/', $path, -1);
        if (count($folders) < 2) {
            return null;
        }
        $shelf = $this->shelfRepository->findOneBy(['library' => $library, 'path' => '/' . $folders[1]]);

        // MySQL ignores letter case and accents: the shelf of "/Café" is not the one of "/Cafe"
        return $shelf?->getPath() === '/' . $folders[1] ? $shelf : null;
    }
}
