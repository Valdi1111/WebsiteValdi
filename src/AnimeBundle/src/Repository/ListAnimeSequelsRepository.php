<?php

namespace App\AnimeBundle\Repository;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\ListAnimeSequels;
use App\AnimeBundle\Model\ListAnimeStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The joins compare the tracker of each table with the parameter: MySQL refuses to compare two texts of tables with
 * different collations, which depend on when each table was created.
 *
 * @extends ServiceEntityRepository<ListAnimeSequels>
 */
class ListAnimeSequelsRepository extends ServiceEntityRepository
{
    /** The anime whose sequels are looked for */
    private const array STATUSES = [ListAnimeStatus::completed, ListAnimeStatus::watching];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ListAnimeSequels::class);
    }

    /**
     * The anime of the list whose sequels were never read, then the ones read longest ago.
     *
     * @return list<int>
     */
    public function findNextToRead(string $tracker, int $limit): array
    {
        return array_column($this->getEntityManager()->createQueryBuilder()
            ->select('a.id')
            ->from(ListAnime::class, 'a')
            ->leftJoin(ListAnimeSequels::class, 's', Join::ON, 's.id = a.id AND s.tracker = :tracker')
            ->where('a.tracker = :tracker')
            ->andWhere('a.status IN (:statuses)')
            ->setParameter('tracker', $tracker)
            ->setParameter('statuses', self::STATUSES)
            ->orderBy('s.checkedAt', \SortDirection::Ascending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult(), 'id');
    }

    /**
     * The anime whose sequels were read, also the ones without any.
     *
     * @return list<array{title: string, sequels: list<array{id: int, title: string, format: ?string, start_date: ?string, url: string}>}>
     */
    public function findRead(string $tracker): array
    {
        return $this->createQueryBuilder('s')
            ->select('a.title, s.sequels')
            ->innerJoin(ListAnime::class, 'a', Join::ON, 's.id = a.id AND a.tracker = :tracker')
            ->where('s.tracker = :tracker')
            ->andWhere('s.sequels IS NOT NULL')
            ->andWhere('a.status IN (:statuses)')
            ->setParameter('tracker', $tracker)
            ->setParameter('statuses', self::STATUSES)
            ->orderBy('a.title', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @param list<array{id: int, title: string, format: ?string, start_date: ?string, url: string}>|null $sequels null when
     *        they could not be read
     */
    public function save(string $tracker, int $id, ?array $sequels, \DateTimeImmutable $checkedAt): void
    {
        $row = $this->find(['tracker' => $tracker, 'id' => $id]) ?? new ListAnimeSequels($tracker, $id);
        $this->getEntityManager()->persist($row->update($sequels, $checkedAt));
        $this->getEntityManager()->flush();
    }
}
