<?php

namespace App\MangaBundle\Repository;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Part>
 *
 * @method Part|null find($id, $lockMode = null, $lockVersion = null)
 * @method Part|null findOneBy(array $criteria, array $orderBy = null)
 * @method Part[]    findAll()
 * @method Part[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class PartRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Part::class);
    }

    /**
     * The parts of a series in their order, without the missing ones.
     *
     * @return list<Part>
     */
    public function findBySeries(Series $series): array
    {
        return $this->findBy(['series' => $series, 'missing' => false], ['position' => \SortDirection::Ascending]);
    }

    /**
     * The ones of these parts that are in a library.
     *
     * @param list<int> $ids
     *
     * @return list<Part>
     */
    public function findInLibrary(Library $library, array $ids): array
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.series', 's')
            ->andWhere('p.id IN (:ids)')
            ->andWhere('s.library = :library')
            ->setParameter('ids', $ids)
            ->setParameter('library', $library)
            ->getQuery()
            ->getResult();
    }

    /**
     * Every part of a library, also the missing ones.
     *
     * @return list<int>
     */
    public function findIdsByLibrary(Library $library): array
    {
        return $this->createQueryBuilder('p')
            ->select('p.id')
            ->innerJoin('p.series', 's')
            ->andWhere('s.library = :library')
            ->setParameter('library', $library)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * The parts of the libraries that can have a cover, by id: whether each one is the first of its series.
     *
     * @param int $after only the ones with a higher id
     *
     * @return array<int, bool>
     */
    public function findWithCover(int $after = 0): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.id', 'p.position')
            ->andWhere('p.id > :after')
            ->andWhere('p.missing = :missing')
            ->andWhere('p.error IS NULL')
            ->addOrderBy('p.id', \SortDirection::Ascending)
            ->setParameter('after', $after)
            ->setParameter('missing', false)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (int $position): bool => $position === 1, array_column($rows, 'position', 'id'));
    }

    /**
     * The first part that can be read of each series: the one that gives the cover, by the id of the series.
     *
     * @param list<int> $ids
     *
     * @return array<int, Part>
     */
    public function findFirst(array $ids): array
    {
        $parts = $this->createQueryBuilder('p')
            ->andWhere('p.series IN (:series)')
            ->andWhere(sprintf('p.position = (SELECT MIN(f.position) FROM %s f WHERE f.series = p.series AND f.missing = :missing AND f.error IS NULL)', Part::class))
            ->andWhere('p.missing = :missing')
            ->setParameter('series', $ids)
            ->setParameter('missing', false)
            ->getQuery()
            ->getResult();

        $first = [];
        foreach ($parts as $part) {
            $first[$part->getSeries()->getId()] = $part;
        }

        return $first;
    }
}
