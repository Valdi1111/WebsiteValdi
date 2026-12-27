<?php

namespace App\CoreBundle\Service\Library;

use App\CoreBundle\Exception\InvalidLibraryFolderException;
use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Library\LibraryFolder;
use App\CoreBundle\Model\Library\LibraryInterface;
use App\CoreBundle\Model\Library\LibraryOverview;
use App\CoreBundle\Model\Library\LibrarySummaryInterface;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Lock\LockFactory;

/**
 * Adds and renames the libraries of a site ("Manage libraries", its admins). Only the database changes: no folder or
 * file is ever created, moved or deleted here. When a library can be deleted, and what goes with it, depends on the
 * site: each one adds its own delete().
 *
 * Two libraries of a site never share a folder, not even one inside the other: the same file would be in the site
 * twice, and the file manager of one would change the files of the other.
 *
 * @template TLibrary of LibraryInterface the entity of the site
 */
abstract class AbstractLibraryManager
{
    /** Length of the columns */
    private const int MAX_LENGTH = 255;

    public function __construct(
        protected readonly EntityManagerInterface $entityManager,
        private readonly LibraryRoots             $roots,
        private readonly LockFactory              $lockFactory,
    ) {
    }

    /**
     * Every library, in the order of the pages.
     *
     * @return list<LibrarySummaryInterface>
     */
    abstract protected function summaries(): array;

    /**
     * @return TLibrary|null
     */
    abstract protected function findByName(string $name): ?LibraryInterface;

    /**
     * A new entity, not saved.
     *
     * @return TLibrary
     */
    abstract protected function build(string $name, string $folder): LibraryInterface;

    /**
     * The lock held while a library is added: each site has its own.
     */
    abstract protected function lockName(): string;

    /**
     * The libraries, which of them have no folder now, and the folders that can be added.
     */
    public function overview(): LibraryOverview
    {
        $libraries = $this->summaries();

        return new LibraryOverview(
            libraries: $libraries,
            unavailable: array_column(array_filter($libraries, static fn (LibrarySummaryInterface $library): bool => !is_dir($library->basePath)), 'id'),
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
        return $this->offered($this->roots->foldersIn($folder), $this->summaries());
    }

    /**
     * Adds a library on an existing folder, stored with its links resolved.
     *
     * @return TLibrary
     *
     * @throws InvalidLibraryFolderException for a folder that cannot be a library (LibraryRoots::resolve())
     * @throws LibraryConflictException      when another library has the name, or the folder, or one above or below it
     */
    public function create(string $name, string $folder): LibraryInterface
    {
        $folder = $this->roots->resolve($folder);
        if (mb_strlen($folder) > self::MAX_LENGTH) {
            throw new InvalidLibraryFolderException('The path of this folder is too long.');
        }
        $name = trim($name);

        // The unique indexes do not see a folder inside another one: only one library is added at a time
        $lock = $this->lockFactory->createLock($this->lockName());
        $lock->acquire(true);
        try {
            $this->assertNameIsFree($name);
            $overlap = $this->overlap($folder, $this->summaries());
            if ($overlap !== null) {
                throw new LibraryConflictException($overlap);
            }
            $library = $this->build($name, $folder);
            $this->entityManager->persist($library);
            $this->flush();
        } finally {
            $lock->release();
        }

        return $library;
    }

    /**
     * @param TLibrary $library
     *
     * @throws LibraryConflictException when another library has the name
     */
    public function rename(LibraryInterface $library, string $name): void
    {
        $name = trim($name);
        $this->assertNameIsFree($name, $library);
        $library->setName($name);
        $this->flush();
    }

    /**
     * @param TLibrary|null $except the library being renamed, which may keep its name
     */
    private function assertNameIsFree(string $name, ?LibraryInterface $except = null): void
    {
        $existing = $this->findByName($name);
        if ($existing !== null && $existing !== $except) {
            throw new LibraryConflictException('Another library already has this name.');
        }
    }

    /**
     * The folders that can be added or lead to one that can: not the folder of a library, nor the ones inside it.
     *
     * @param list<string>                  $folders   links resolved
     * @param list<LibrarySummaryInterface> $libraries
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
    private static function folderOf(LibrarySummaryInterface $library): string
    {
        $folder = Path::canonicalize($library->basePath);

        return realpath($folder) ?: $folder;
    }

    /**
     * Why a folder (links resolved) cannot be added next to the libraries; null when it can.
     *
     * @param list<LibrarySummaryInterface> $libraries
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
