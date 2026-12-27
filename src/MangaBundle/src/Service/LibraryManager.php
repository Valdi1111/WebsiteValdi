<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Service\Library\AbstractLibraryManager;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Lock\LockFactory;

/**
 * Adds, renames and deletes the libraries of the manga ("Manage libraries", manga admins).
 *
 * @extends AbstractLibraryManager<Library>
 */
class LibraryManager extends AbstractLibraryManager
{
    public function __construct(
        EntityManagerInterface             $entityManager,
        private readonly LibraryRepository $libraryRepository,
        private readonly PartRepository    $partRepository,
        private readonly CacheManager      $cacheManager,
        private readonly ScanProgress      $scanProgress,
        LibraryRoots                       $roots,
        LockFactory                        $lockFactory,
    ) {
        parent::__construct($entityManager, $roots, $lockFactory);
    }

    /**
     * Deletes a library with its series, their covers and the progress of every user in them. Its folder and its files
     * stay as they are.
     *
     * @throws LibraryConflictException while a scan of it runs: the series stored before the libraries may be joining it,
     *                                  and the admin confirmed without seeing them
     */
    public function delete(Library $library): void
    {
        if (($this->scanProgress->of($library)->get()['status'] ?? null) === 'running') {
            throw new LibraryConflictException('A scan of this library is running: delete it when the scan is over.');
        }
        $parts = $this->partRepository->findIdsByLibrary($library);
        // Without a path the cache removes every cover, also the ones of the other libraries
        if ($parts !== []) {
            $this->cacheManager->remove(array_map(strval(...), $parts), CoverUrlGenerator::FILTERS);
        }
        // The foreign keys delete the series, and all that hangs on them
        $this->entityManager->remove($library);
        $this->entityManager->flush();
    }

    protected function summaries(): array
    {
        return $this->libraryRepository->findSummaries();
    }

    protected function findByName(string $name): ?Library
    {
        return $this->libraryRepository->findOneBy(['name' => $name]);
    }

    protected function build(string $name, string $folder): Library
    {
        return new Library($name, $folder);
    }

    protected function lockName(): string
    {
        return 'manga.libraries';
    }
}
