<?php

namespace App\BooksBundle\Service\Relink;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Exception\RelinkException;
use App\BooksBundle\Exception\ShelfFolderNotFoundException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\BooksBundle\Service\ShelfCreator;
use App\CoreBundle\Model\Library\FileMatcher;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Relink" of the admins, for a shelf whose folder was renamed: it goes on with the folder that an admin says it is now, and
 * so do its books, each with its file there (Relinker).
 */
class ShelfRelinker
{
    public function __construct(
        private readonly BookFileLocator        $locator,
        private readonly BookRepository         $bookRepository,
        private readonly ShelfRepository        $shelfRepository,
        private readonly ShelfCreator           $shelfCreator,
        private readonly Relinker               $relinker,
        private readonly RelinkedMetadata       $metadata,
        private readonly CoverStore             $covers,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The other folders at the root of the library that hold .epub files, the ones with the most files in common first.
     *
     * @return list<array{id: string, title: string, path: string, files_count: int, matches: int}> `title`: the name of the
     *         shelf that the folder has already, else of the folder
     *
     * @throws RelinkException when the folder is there, or the library cannot be reached
     */
    public function candidates(Shelf $gone): array
    {
        $library = $this->libraryOf($gone);
        $books = $this->findMissing($library, $gone);
        $folders = $names = [];
        foreach ($this->relinker->findFiles($library) as $path) {
            $end = strpos($path, '/', 1);
            if ($end !== false) {
                $folders[substr($path, 0, $end)][] = $path;
            }
        }
        foreach ($library->getShelves() as $shelf) {
            $names[(string) $shelf->getPath()] = (string) $shelf->getName();
        }

        $candidates = [];
        foreach ($folders as $folder => $files) {
            $candidates[] = [
                'id' => $folder,
                'title' => $names[$folder] ?? substr($folder, 1),
                'path' => $folder,
                'files_count' => count($files),
                'matches' => count(self::match($books, (string) $gone->getPath(), $files, $folder)),
            ];
        }
        // Stable: by path among the ones with the same matches
        usort($candidates, static fn (array $a, array $b): int => $b['matches'] <=> $a['matches']);

        return $candidates;
    }

    /**
     * The shelf stays, with its name and its series, and takes the folder. When the folder has a shelf already, that one
     * goes, and what an admin wrote for it passes to the one that stays (RelinkedMetadata). Every book of the folder is in
     * the shelf then, and the ones without a file there stay missing.
     *
     * @throws RelinkException when the folder of the shelf is there, or the target cannot be its folder
     */
    public function relink(Shelf $gone, string $target): void
    {
        $library = $this->libraryOf($gone);
        try {
            $folder = $this->shelfCreator->checkFolder($library, $target);
        } catch (InvalidBookPathException|ShelfFolderNotFoundException) {
            throw RelinkException::notFound('The folder to relink it to was not found at the root of the library.');
        }
        // MySQL ignores letter case and accents: for "/Saga" it also finds the shelf of "/saga", another folder
        $other = $this->shelfRepository->findOneBy(['library' => $library, 'path' => $folder]);
        if ($other === $gone) {
            $other = null;
        } elseif ($other !== null && $other->getPath() !== $folder) {
            throw RelinkException::conflict(sprintf('The shelf “%s” is in the way: the name of its folder differs only in letter case or accents.', $other->getName()));
        }

        $books = $this->findMissing($library, $gone);
        $files = $this->relinker->findFiles($library, $folder);
        $registered = [];
        foreach ($this->bookRepository->getWithPath($library, $folder) as $book) {
            $registered[(string) $book->getUrl()] = $book;
        }
        $links = [];
        foreach (self::match($books, (string) $gone->getPath(), $files, $folder) as $id => $index) {
            $links[] = [$books[$id], $files[$index], $registered[$files[$index]] ?? null];
        }
        $joining = [...array_values($registered), ...($other === null ? [] : $this->bookRepository->findByShelf($other))];

        $otherId = $other?->getId();
        $this->relinker->relink($library, $links, $gone, function () use ($gone, $other, $folder, $joining): void {
            foreach ($joining as $book) {
                $book->setShelf($gone);
            }
            if ($other !== null) {
                if ($gone->getRanobedbId() === null) {
                    $gone->setRanobedbId($other->getRanobedbId())->setRanobedbManual($other->isRanobedbManual());
                    foreach ($other->getSeries() as $series) {
                        $gone->copySeries($series);
                    }
                }
                foreach ($other->getParts() as $part) {
                    $gone->copyPart($part, $other->findSeries((int) $part->getRanobedbId()));
                }
                $gone->setOriginalUrl($gone->getOriginalUrl() ?? $other->getOriginalUrl())
                    ->setTranslationGroup($gone->getTranslationGroup() ?? $other->getTranslationGroup());
                $name = $this->metadata->keepShelf($gone, $other);
                $this->entityManager->remove($other);
                // Doctrine updates before it deletes, and two shelves cannot have the same folder or the same name
                $this->entityManager->flush();
                if ($name !== null) {
                    $gone->setName($name);
                }
            }
            $gone->setPath($folder)->setMissing(false);
        });
        if ($otherId !== null) {
            $this->covers->clean("shelves/$otherId");
        }
    }

    /**
     * A book goes on with the file at the same place below the new folder, else with the one of the same name, when only one
     * file of each side has it.
     *
     * @param array<int, Book> $books by id
     * @param list<string>     $files
     *
     * @return array<int, int> the index of the file by the id of the book
     */
    private static function match(array $books, string $oldFolder, array $files, string $newFolder): array
    {
        $below = static fn (string $path, string $folder): string => str_starts_with($path, $folder . '/') ? substr($path, strlen($folder)) : $path;

        return FileMatcher::match(
            array_map(static fn (Book $book): string => $below((string) $book->getUrl(), $oldFolder), $books),
            array_map(static fn (string $path): string => $below($path, $newFolder), $files),
            [
                static fn (string $path): string => $path,
                static fn (string $path): string => substr($path, strrpos($path, '/') + 1),
            ],
        );
    }

    /**
     * @return array<int, Book> the books of the shelf without file, by id
     */
    private function findMissing(Library $library, Shelf $shelf): array
    {
        $books = [];
        foreach ($this->bookRepository->findByShelf($shelf) as $book) {
            $books[(int) $book->getId()] = $book;
        }
        $missing = $this->locator->findMissing($library, array_map(static fn (Book $book): array => ['id' => (int) $book->getId(), 'url' => (string) $book->getUrl()], $books));

        return array_intersect_key($books, array_flip($missing));
    }

    private function libraryOf(Shelf $gone): Library
    {
        $library = $gone->getLibrary();
        try {
            if ($this->locator->hasFolder($library, (string) $gone->getPath())) {
                throw RelinkException::onDisk();
            }
        } catch (LibraryUnavailableException) {
            throw RelinkException::unavailable();
        }

        return $library;
    }
}
