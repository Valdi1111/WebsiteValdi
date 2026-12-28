<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Repository\PartRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Removes parts and series from the database, with what the site made of them (PartCache). The foreign keys take the
 * progress of every user. No file is deleted. The caller flushes.
 */
class RowRemover
{
    public function __construct(
        private readonly PartRepository         $partRepository,
        private readonly PartCache              $cache,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<Part> $parts
     */
    public function removeParts(array $parts): void
    {
        $this->cache->remove(array_map(static fn (Part $part): int => (int) $part->getId(), $parts));
        array_walk($parts, $this->entityManager->remove(...));
    }

    public function removeSeries(Series $series): void
    {
        // Not left to the foreign key: Doctrine refuses to go on with a part whose series it has deleted
        $this->removeParts($this->partRepository->findBy(['series' => $series]));
        $this->cache->removeSeries([(int) $series->getId()]);
        $this->entityManager->remove($series);
    }
}
