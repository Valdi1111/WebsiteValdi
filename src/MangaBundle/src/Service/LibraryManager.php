<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Library\AbstractLibraryManager;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\SeriesRepository;
use Doctrine\ORM\EntityManagerInterface;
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
        private readonly SeriesRepository  $seriesRepository,
        private readonly PartRepository    $partRepository,
        private readonly PartCache         $cache,
        private readonly ScanProgress      $scanProgress,
        LibraryRoots                       $roots,
        LockFactory                        $lockFactory,
        private readonly ActivityLog       $activityLog,
    ) {
        parent::__construct($entityManager, $roots, $lockFactory);
    }

    /**
     * Deletes a library with its series, their covers and the progress of every user in them. Its folder and its files
     * stay as they are.
     *
     * @throws LibraryConflictException while a scan of it runs: the series it adds are not in the confirmation
     */
    public function delete(Library $library): void
    {
        if (($this->scanProgress->of($library)->get()['status'] ?? null) === 'running') {
            throw new LibraryConflictException('A scan of this library is running: delete it when the scan is over.');
        }
        $this->cache->remove($this->partRepository->findIdsByLibrary($library));
        $this->cache->removeSeries($this->seriesRepository->findIdsByLibrary($library));
        // The foreign keys delete the series, and all that hangs on them
        $id = (int) $library->getId();
        $this->entityManager->remove($library);
        $this->entityManager->flush();
        $this->activityLog->forgetLibrary(ActivitySite::Manga, $id);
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
