<?php

namespace App\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Progress>
 *
 * @method Progress|null find($id, $lockMode = null, $lockVersion = null)
 * @method Progress|null findOneBy(array $criteria, array $orderBy = null)
 * @method Progress[]    findAll()
 * @method Progress[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ProgressRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Progress::class);
    }

    /**
     * The progress of a user in some parts, by the id of the part.
     *
     * @param array<Part> $parts
     *
     * @return array<int, Progress>
     */
    public function findByParts(User $user, array $parts): array
    {
        $progress = [];
        foreach ($this->findBy(['user' => $user, 'part' => $parts]) as $row) {
            $progress[$row->getPart()->getId()] = $row;
        }

        return $progress;
    }
}
