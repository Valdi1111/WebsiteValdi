<?php

namespace App\MangaBundle\Repository;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\SeriesListQuery;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\SeriesListSort;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Series>
 *
 * @method Series|null find($id, $lockMode = null, $lockVersion = null)
 * @method Series|null findOneBy(array $criteria, array $orderBy = null)
 * @method Series[]    findAll()
 * @method Series[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SeriesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Series::class);
    }

    /**
     * One page of the list of a library, without the missing series.
     *
     * @return array{series: Series[], series_count: int, total_count: int} `series_count` counts the series that
     *         match, `total_count` all of them
     */
    public function search(Library $library, User $user, SeriesListQuery $query): array
    {
        $all = $this->createQueryBuilder('s')
            ->andWhere('s.library = :library')
            ->andWhere('s.missing = :missing')
            ->setParameter('library', $library)
            ->setParameter('missing', false);
        $filtered = clone $all;
        foreach ($query->terms() as $i => $term) {
            // The collation of the path tells upper and lower case apart
            $filtered->andWhere("(s.title LIKE :term$i OR LOWER(s.path) LIKE LOWER(:term$i))")
                ->setParameter("term$i", '%' . addcslashes($term, '%_\\') . '%');
        }

        $page = (clone $filtered)
            ->setFirstResult($query->offset)
            ->setMaxResults($query->limit);
        $direction = $query->direction();
        match ($query->sort) {
            SeriesListSort::Recent => $page
                ->leftJoin(Part::class, 'p', Join::ON, 'p.series = s AND p.missing = :missing')
                ->leftJoin(Progress::class, 'pr', Join::ON, 'pr.part = p AND pr.user = :user')
                ->addSelect('COALESCE(MAX(pr.lastRead), s.created) AS HIDDEN sortRecent')
                ->setParameter('user', $user)
                ->groupBy('s')
                ->addOrderBy('sortRecent', $direction),
            SeriesListSort::Updated => $page->addOrderBy('s.updated', $direction),
            SeriesListSort::Title => $page->addOrderBy('s.title', $direction),
        };
        $page->addOrderBy('s.id', $direction);

        return [
            'series' => $page->getQuery()->getResult(),
            'series_count' => $this->countSeries($filtered),
            'total_count' => $this->countSeries($all),
        ];
    }

    private function countSeries(QueryBuilder $qb): int
    {
        return (int) (clone $qb)->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * The series of every library by title, without the missing ones.
     *
     * @return list<Series>
     */
    public function findInLibraries(): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('l')
            ->innerJoin('s.library', 'l')
            ->andWhere('s.missing = :missing')
            ->setParameter('missing', false)
            ->addOrderBy('s.title', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The series of every library with numbered volumes, without the missing ones. The ones whose releases were read
     * longest ago come first: a check that stops halfway leaves the others for the next one.
     *
     * @return list<int>
     */
    public function findIdsWithVolumes(): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.library IS NOT NULL')
            ->andWhere('s.missing = :missing')
            ->andWhere(sprintf('EXISTS (SELECT p.id FROM %s p WHERE p.series = s AND p.missing = :missing AND p.kind = :volume AND p.number IS NOT NULL)', Part::class))
            ->setParameter('missing', false)
            ->setParameter('volume', PartKind::Volume)
            ->addOrderBy('s.releasesChecked', \SortDirection::Ascending)
            ->addOrderBy('s.title', \SortDirection::Ascending);

        return array_column($qb->getQuery()->getArrayResult(), 'id');
    }

    /**
     * The highest number of the volumes of each series, by the id of the series.
     *
     * @param list<int> $ids
     *
     * @return array<int, float>
     */
    public function lastVolumes(array $ids): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(p.series) AS series', 'MAX(p.number) AS last')
            ->from(Part::class, 'p')
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.missing = :missing')
            ->andWhere('p.kind = :volume')
            ->andWhere('p.number IS NOT NULL')
            ->groupBy('p.series')
            ->setParameter('series', $ids)
            ->setParameter('missing', false)
            ->setParameter('volume', PartKind::Volume)
            ->getQuery()
            ->getArrayResult();

        return array_map(floatval(...), array_column($rows, 'last', 'series'));
    }

    /**
     * How many parts each series has, and how many the user read, by the id of the series.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{series: int, parts: int, volumes: int, finished: int, lastRead: ?string}>
     */
    public function statistics(User $user, array $ids): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select(
                'IDENTITY(p.series) AS series',
                'COUNT(p.id) AS parts',
                'SUM(CASE WHEN p.kind = :volume THEN 1 ELSE 0 END) AS volumes',
                'SUM(CASE WHEN pr.finished = :finished THEN 1 ELSE 0 END) AS finished',
                'MAX(pr.lastRead) AS lastRead',
            )
            ->from(Part::class, 'p')
            ->leftJoin(Progress::class, 'pr', Join::ON, 'pr.part = p AND pr.user = :user')
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.missing = :missing')
            ->groupBy('p.series')
            ->setParameter('volume', PartKind::Volume)
            ->setParameter('finished', true)
            ->setParameter('missing', false)
            ->setParameter('user', $user)
            ->setParameter('series', $ids)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, null, 'series');
    }
}
