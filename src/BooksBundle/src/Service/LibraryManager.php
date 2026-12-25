<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\InvalidLibraryFolderException;
use App\BooksBundle\Exception\LibraryConflictException;
use App\BooksBundle\Model\LibraryFolder;
use App\BooksBundle\Model\LibraryOverview;
use App\BooksBundle\Model\LibrarySummary;
use App\BooksBundle\Repository\LibraryRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;

/**
 * Adds, renames and deletes the libraries ("Manage libraries", books admins). Only the database changes: no folder or
 * file is ever created, moved or deleted here.
 *
 * Two libraries never share a folder, not even one inside the other: the same file would be two books, and the file
 * manager of one would change the files of the other.
 */
class LibraryManager
{
    /** Length of the columns */
    private const int MAX_LENGTH = 255;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LibraryRepository      $libraries,
        private readonly LibraryRoots           $roots,
        private readonly LockFactory            $lockFactory,
    ) {
    }

    /**
     * The libraries, which of them have no folder now, and the folders that can be added.
     */
    public function overview(): LibraryOverview
    {
        $libraries = $this->libraries->findSummaries();

        return new LibraryOverview(
            libraries: $libraries,
            unavailable: array_column(array_filter($libraries, static fn (LibrarySummary $library): bool => !is_dir($library->basePath)), 'id'),
            roots: $this->roots->roots(),
            ignoredRoots: $this->roots->ignored(),
            folders: $this->offered($this->roots->folders(), $libraries),
        );
    }

    /**
     * The folders right inside another one, to go down to the one of a new library level by level.
     *
     * @return list<LibraryFolder>
     *
     * @throws InvalidLibraryFolderException for a folder that is not below the allowed ones, or cannot be read
     */
    public function foldersIn(string $folder): array
    {
        return $this->offered($this->roots->foldersIn($folder), $this->libraries->findSummaries());
    }

    /**
     * Adds a library on an existing folder, stored with its links resolved.
     *
     * @throws InvalidLibraryFolderException for a folder that cannot be a library (LibraryRoots::resolve())
     * @throws LibraryConflictException      when another library has the name, or the folder, or one above or below it
     */
    public function create(string $name, string $folder): Library
    {
        $folder = $this->roots->resolve($folder);
        if (mb_strlen($folder) > self::MAX_LENGTH) {
            throw new InvalidLibraryFolderException('The path of this folder is too long.');
        }
        $name = trim($name);

        // The unique indexes do not see a folder inside another one: only one library is added at a time
        $lock = $this->lockFactory->createLock('books.libraries');
        $lock->acquire(true);
        try {
            $this->assertNameIsFree($name);
            $overlap = $this->overlap($folder, $this->libraries->findSummaries());
            if ($overlap !== null) {
                throw new LibraryConflictException($overlap);
            }
            $library = new Library()->setName($name)->setBasePath($folder);
            $this->entityManager->persist($library);
            $this->flush();
        } finally {
            $lock->release();
        }

        return $library;
    }

    /**
     * @throws LibraryConflictException when another library has the name
     */
    public function rename(Library $library, string $name): void
    {
        $name = trim($name);
        $this->assertNameIsFree($name, $library);
        $library->setName($name);
        $this->flush();
    }

    /**
     * Deletes a library that has no books and no shelves left (their foreign keys would let them stay, in no library).
     * Its folder and its files stay as they are.
     *
     * The row of the library is locked first: a book or a shelf being added at the same time waits for it, or is
     * already saved and counted.
     *
     * @throws LibraryConflictException when it still has books or shelves
     */
    public function delete(Library $library): void
    {
        [$books, $shelves] = $this->entityManager->wrapInTransaction(function (EntityManagerInterface $entityManager) use ($library): array {
            $entityManager->lock($library, LockMode::PESSIMISTIC_WRITE);
            $content = $this->libraries->countContent($library);
            if ($content === [0, 0]) {
                $entityManager->remove($library);
            }

            return $content;
        });
        if ($books > 0 || $shelves > 0) {
            throw new LibraryConflictException(sprintf(
                'This library still has %d %s and %d %s: delete them first.',
                $books,
                $books === 1 ? 'book' : 'books',
                $shelves,
                $shelves === 1 ? 'shelf' : 'shelves',
            ));
        }
    }

    /**
     * @param ?Library $except the library being renamed, which may keep its name
     */
    private function assertNameIsFree(string $name, ?Library $except = null): void
    {
        $existing = $this->libraries->findOneBy(['name' => $name]);
        if ($existing !== null && $existing !== $except) {
            throw new LibraryConflictException('Another library already has this name.');
        }
    }

    /**
     * The folders that can be added or lead to one that can: not the folder of a library, nor the ones inside it.
     *
     * @param list<string>         $folders   links resolved
     * @param list<LibrarySummary> $libraries
     *
     * @return list<LibraryFolder>
     */
    private function offered(array $folders, array $libraries): array
    {
        $taken = array_map(self::folderOf(...), $libraries);
        $offered = [];
        foreach ($folders as $folder) {
            if (!array_any($taken, static fn (string $library): bool => Path::isBasePath($library, $folder))) {
                $offered[] = new LibraryFolder(
                    $folder,
                    containsLibrary: array_any($taken, static fn (string $library): bool => Path::isBasePath($folder, $library)),
                );
            }
        }

        return $offered;
    }

    /**
     * The folder of a library with its links resolved; as it is stored when its disk is not mounted.
     */
    private static function folderOf(LibrarySummary $library): string
    {
        $folder = Path::canonicalize($library->basePath);

        return realpath($folder) ?: $folder;
    }

    /**
     * Why a folder (links resolved) cannot be added next to the libraries; null when it can.
     *
     * @param list<LibrarySummary> $libraries
     */
    private function overlap(string $folder, array $libraries): ?string
    {
        foreach ($libraries as $library) {
            $other = self::folderOf($library);
            if ($folder === $other) {
                return sprintf('This folder is already the library "%s".', $library->name);
            }
            if (Path::isBasePath($other, $folder)) {
                return sprintf('This folder is inside the library "%s".', $library->name);
            }
            if (Path::isBasePath($folder, $other)) {
                return sprintf('This folder contains the library "%s".', $library->name);
            }
        }

        return null;
    }

    /**
     * The unique indexes have the last word: they also refuse what the checks cannot see, a name saved a moment ago or
     * a folder whose path differs only in letter case or accents.
     */
    private function flush(): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            throw new LibraryConflictException('Another library already has this name, or the same folder.', previous: $e);
        }
    }
}
