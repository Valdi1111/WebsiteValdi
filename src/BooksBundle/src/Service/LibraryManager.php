<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\LibraryRepository;
use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Library\AbstractLibraryManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Adds, renames and deletes the libraries of the books ("Manage libraries", books admins).
 *
 * @extends AbstractLibraryManager<Library>
 */
class LibraryManager extends AbstractLibraryManager
{
    public function __construct(
        EntityManagerInterface             $entityManager,
        private readonly LibraryRepository $libraries,
        LibraryRoots                       $roots,
        LockFactory                        $lockFactory,
        private readonly ActivityLog       $activityLog,
    ) {
        parent::__construct($entityManager, $roots, $lockFactory);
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
        // The entity has none once it is deleted
        $id = (int) $library->getId();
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
        $this->activityLog->forgetLibrary(ActivitySite::Books, $id);
    }

    protected function summaries(): array
    {
        return $this->libraries->findSummaries();
    }

    protected function findByName(string $name): ?Library
    {
        return $this->libraries->findOneBy(['name' => $name]);
    }

    protected function build(string $name, string $folder): Library
    {
        return new Library()->setName($name)->setBasePath($folder);
    }

    protected function lockName(): string
    {
        return 'books.libraries';
    }
}
