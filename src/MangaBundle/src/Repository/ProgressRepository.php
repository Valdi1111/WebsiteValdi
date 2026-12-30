<?php

namespace App\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Model\DiskState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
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

    /**
     * Every part of some series in their order, without the missing ones, with where the user is in it: null when it was
     * never opened. Without the entities, because a series can have hundreds of parts.
     *
     * @param list<int> $series
     *
     * @return list<array{id: int, series: int, error: ?string, counted: bool, page: ?int, finished: ?bool, lastRead: ?\DateTimeImmutable}>
     */
    public function findBySeries(User $user, array $series): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('p.id', 'IDENTITY(p.series) AS series', 'p.error', 'p.counted', 'pr.page', 'pr.finished', 'pr.lastRead')
            ->from(Part::class, 'p')
            ->leftJoin(Progress::class, 'pr', Join::ON, 'pr.part = p AND pr.user = :user')
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.state = :present')
            ->addOrderBy('p.position', \SortDirection::Ascending)
            ->setParameter('user', $user)
            ->setParameter('series', $series)
            ->setParameter('present', DiskState::Present)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The ones of these parts in which any user has a progress.
     *
     * @param array<Part> $parts
     *
     * @return list<int> their ids
     */
    public function findRead(array $parts): array
    {
        return $this->createQueryBuilder('pr')
            ->select('DISTINCT IDENTITY(pr.part)')
            ->andWhere('pr.part IN (:parts)')
            ->setParameter('parts', $parts)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * How many users have a progress in these series and in these parts.
     *
     * @param list<int> $series
     * @param list<int> $parts
     */
    public function countUsers(array $series, array $parts): int
    {
        return (int) $this->createQueryBuilder('pr')
            ->select('COUNT(DISTINCT pr.user)')
            ->innerJoin('pr.part', 'p')
            ->andWhere('p.series IN (:series) OR p.id IN (:parts)')
            ->setParameter('series', $series)
            ->setParameter('parts', $parts)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
