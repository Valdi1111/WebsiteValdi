<?php

namespace App\MangaBundle\Repository;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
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
     * The parts of a series in their order, the missing ones last, without the ignored ones.
     *
     * @return list<Part>
     */
    public function findBySeries(Series $series): array
    {
        return $this->findBy(['series' => $series, 'state' => [DiskState::Present, DiskState::Missing]], ['position' => \SortDirection::Ascending]);
    }

    /**
     * The ones of these parts that are in a library, without the ignored ones.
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
            ->andWhere('p.state <> :ignored')
            ->setParameter('ids', $ids)
            ->setParameter('library', $library)
            ->setParameter('ignored', DiskState::Ignored)
            ->getQuery()
            ->getResult();
    }

    /**
     * Every part of a library, also the missing and the ignored ones.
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
     * How many parts would go with these series and these parts, and their bytes on the disk.
     *
     * @param list<int> $series
     * @param list<int> $parts
     *
     * @return array{parts: int, missing: int, size: int} also of the ignored parts of the series: they go with it
     */
    public function measure(array $series, array $parts): array
    {
        $row = $this->createQueryBuilder('p')
            ->select(
                'COUNT(p.id) AS parts',
                'SUM(CASE WHEN p.state = :missing THEN 1 ELSE 0 END) AS missing',
                'SUM(CASE WHEN p.state <> :missing THEN p.size ELSE 0 END) AS size',
            )
            ->andWhere('p.series IN (:series) OR p.id IN (:parts)')
            ->setParameter('series', $series)
            ->setParameter('parts', $parts)
            ->setParameter('missing', DiskState::Missing)
            ->getQuery()
            ->getArrayResult()[0] ?? [];

        return ['parts' => (int) ($row['parts'] ?? 0), 'missing' => (int) ($row['missing'] ?? 0), 'size' => (int) ($row['size'] ?? 0)];
    }

    /**
     * What identifies the parts of every series that is on the disk, without the entities: there can be thousands.
     *
     * @return list<array{id: int, series: int, path: string, type: PartType, kind: PartKind, number: ?float}> only the
     *         parts that are there too
     */
    public function findPresentKeys(): array
    {
        return $this->createQueryBuilder('p')
            ->select('p.id', 'IDENTITY(p.series) AS series', 'p.path', 'p.type', 'p.kind', 'p.number')
            ->innerJoin('p.series', 's')
            ->andWhere('p.state = :present')
            ->andWhere('s.state = :present')
            ->setParameter('present', DiskState::Present)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The parts of the libraries that can have a cover, in the order to make them: the first ones of every series, whose
     * cover is the one of the series, then the second ones, and so on. The top of each page is there before the rest.
     *
     * @return array<int, array{series: int, first: bool}> by id; `first`: no other one of its series comes before it
     */
    public function findWithCover(): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p.id', 'IDENTITY(p.series) AS series')
            ->andWhere('p.state = :present')
            ->andWhere('p.error IS NULL')
            ->addOrderBy('p.position', \SortDirection::Ascending)
            ->addOrderBy('p.id', \SortDirection::Ascending)
            ->setParameter('present', DiskState::Present)
            ->getQuery()
            ->getArrayResult();

        $parts = $seen = [];
        foreach ($rows as ['id' => $id, 'series' => $series]) {
            $parts[$id] = ['series' => (int) $series, 'first' => !isset($seen[$series])];
            $seen[$series] = true;
        }

        return $parts;
    }

    /**
     * The first part that can be read of each series: the one that gives the cover, by the id of the series. The missing
     * parts are last, so one of them counts only when no other one can be read: its cover may still be in the cache.
     *
     * NOT EXISTS and not MIN(position), whose time grows with the square of the number of parts.
     *
     * @param list<int> $ids
     *
     * @return array<int, Part>
     */
    public function findFirst(array $ids): array
    {
        $parts = $this->createQueryBuilder('p')
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.state <> :ignored')
            ->andWhere('p.error IS NULL')
            ->andWhere(sprintf('NOT EXISTS (SELECT f.id FROM %s f WHERE f.series = p.series AND f.state <> :ignored AND f.error IS NULL AND f.position < p.position)', Part::class))
            ->setParameter('series', $ids)
            ->setParameter('ignored', DiskState::Ignored)
            ->getQuery()
            ->getResult();

        $first = [];
        foreach ($parts as $part) {
            $first[$part->getSeries()->getId()] = $part;
        }

        return $first;
    }

    /**
     * These parts with their series, by id.
     *
     * @param list<int> $ids
     *
     * @return array<int, Part>
     */
    public function findWithSeries(array $ids): array
    {
        return $this->createQueryBuilder('p', 'p.id')
            ->addSelect('s')
            ->innerJoin('p.series', 's')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * How many parts each series got at a time, the last ones first, without the ones an admin took out of the counts. A
     * scan adds many parts in the same second, so there are far fewer rows than parts.
     *
     * @param list<int> $series
     *
     * @return list<array{series: int, created: \DateTimeImmutable, parts: int, volumes: int, part: int}> `part`: the id
     *         of one of them
     */
    public function findAdditions(array $series): array
    {
        return $this->createQueryBuilder('p')
            ->select(
                'IDENTITY(p.series) AS series',
                'p.created',
                'COUNT(p.id) AS parts',
                'SUM(CASE WHEN p.kind = :volume THEN 1 ELSE 0 END) AS volumes',
                'MAX(p.id) AS part',
            )
            ->andWhere('p.series IN (:series)')
            ->andWhere('p.state = :present')
            ->andWhere('p.counted = :counted')
            ->groupBy('p.series')
            ->addGroupBy('p.created')
            ->addOrderBy('p.created', \SortDirection::Descending)
            ->setParameter('volume', PartKind::Volume)
            ->setParameter('counted', true)
            ->setParameter('series', $series)
            ->setParameter('present', DiskState::Present)
            ->getQuery()
            ->getArrayResult();
    }
}
