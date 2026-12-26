<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Reads the released volumes of the series of every shelf of a library, one shelf after the other, and tells its
 * progress (ReleaseCheckProgress).
 *
 * @phpstan-import-type Check from ReleaseCheckProgress
 */
class ReleaseChecker
{
    public function __construct(
        private readonly ShelfRepository        $shelfRepository,
        private readonly ShelfReleaseUpdater    $updater,
        private readonly ReleaseCheckProgress   $progress,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * An error on one series does not stop the others; when RanobeDB cannot be reached the check fails.
     *
     * @return Check
     */
    public function check(int $library): array
    {
        $ids = array_map(static fn (Shelf $shelf): ?int => $shelf->getId(), $this->shelfRepository->findBy(['library' => $library], ['name' => 'ASC']));
        $check = $this->progress->start($library, count($ids));

        foreach ($ids as $id) {
            // Read again: it takes minutes, and an admin may edit or delete a shelf meanwhile
            $this->entityManager->clear();
            $shelf = $this->shelfRepository->find($id);
            if ($shelf !== null) {
                $item = ['id' => $id, 'name' => $shelf->getName()];
                try {
                    if (!$this->updater->update($shelf)) {
                        $check['unlinked'][] = $item;
                    }
                    $this->entityManager->flush();
                } catch (TransportExceptionInterface) {
                    return $this->progress->save(['status' => 'failed', 'error' => 'RanobeDB cannot be reached: try again later.'] + $check);
                } catch (HttpClientException) {
                    $check['errors'][] = $item;
                }
            }
            ++$check['processed'];
            $this->progress->save($check);
        }

        return $this->progress->save(['status' => 'completed'] + $check);
    }
}
