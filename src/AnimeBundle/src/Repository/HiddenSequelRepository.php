<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\HiddenSequel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HiddenSequel>
 */
class HiddenSequelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HiddenSequel::class);
    }

    /**
     * @return list<int>
     */
    public function findIds(string $tracker): array
    {
        return array_map(static fn(HiddenSequel $sequel): int => $sequel->getId(), $this->findBy(['tracker' => $tracker]));
    }

    public function hide(string $tracker, int $id): void
    {
        if ($this->find(['tracker' => $tracker, 'id' => $id]) === null) {
            $this->getEntityManager()->persist(new HiddenSequel($tracker, $id));
            $this->getEntityManager()->flush();
        }
    }

    public function restore(string $tracker, int $id): void
    {
        $sequel = $this->find(['tracker' => $tracker, 'id' => $id]);
        if ($sequel !== null) {
            $this->getEntityManager()->remove($sequel);
            $this->getEntityManager()->flush();
        }
    }
}
