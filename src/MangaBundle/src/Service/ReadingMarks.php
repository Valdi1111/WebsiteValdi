<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Repository\ProgressRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a user read, of some parts together. The caller flushes.
 */
class ReadingMarks
{
    public function __construct(
        private readonly ProgressRepository     $progressRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Marks some parts as read, or as if the user had never opened them.
     *
     * @param list<Part> $parts
     */
    public function mark(User $user, array $parts, bool $read): void
    {
        $progress = $this->progressRepository->findByParts($user, $parts);
        if (!$read) {
            array_walk($progress, fn (Progress $row) => $this->entityManager->remove($row));

            return;
        }
        foreach ($parts as $part) {
            $this->of($user, $part, $progress)->read(1, true);
        }
    }

    /**
     * The progress of a user in a part, a new one when there is none.
     *
     * @param ?array<int, Progress> $progress the ones already read, by the id of the part
     */
    public function of(User $user, Part $part, ?array $progress = null): Progress
    {
        $progress ??= $this->progressRepository->findByParts($user, [$part]);
        $row = $progress[$part->getId()] ?? null;
        if ($row === null) {
            $row = new Progress($part, $user);
            $this->entityManager->persist($row);
        }

        return $row;
    }
}
