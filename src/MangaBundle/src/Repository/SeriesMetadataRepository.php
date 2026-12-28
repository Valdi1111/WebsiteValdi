<?php

namespace App\MangaBundle\Repository;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Entity\SeriesMetadata;
use App\MangaBundle\Model\DiskState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SeriesMetadata>
 *
 * @method SeriesMetadata|null find($id, $lockMode = null, $lockVersion = null)
 * @method SeriesMetadata|null findOneBy(array $criteria, array $orderBy = null)
 * @method SeriesMetadata[]    findAll()
 * @method SeriesMetadata[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class SeriesMetadataRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SeriesMetadata::class);
    }

    /**
     * The metadata of a series, new ones when it has none yet: they are saved with the next flush.
     */
    public function findOrNew(Series $series): SeriesMetadata
    {
        $metadata = $this->find($series->getId());
        if ($metadata === null) {
            $metadata = new SeriesMetadata($series);
            $this->getEntityManager()->persist($metadata);
        }

        return $metadata;
    }

    /**
     * @param list<int> $ids of the series
     *
     * @return array<int, SeriesMetadata> by the id of the series
     */
    public function findBySeries(array $ids): array
    {
        $metadata = [];
        foreach ($ids === [] ? [] : $this->findBy(['series' => $ids]) as $row) {
            $metadata[(int) $row->getSeries()->getId()] = $row;
        }

        return $metadata;
    }

    /**
     * Reads a series again from the database, with its metadata, its parts and their metadata: the same objects get what
     * others saved since they were read. For who waited for MangaBaka, right before a change: Doctrine writes only the
     * fields that change, so an edit of an admin would be half overwritten.
     *
     * @return bool false when the series is not there any more
     */
    public function reload(Series $series): bool
    {
        $rows = [];
        foreach ([
            sprintf('SELECT s FROM %s s WHERE s.id = :id', Series::class),
            sprintf('SELECT m FROM %s m WHERE m.series = :id', SeriesMetadata::class),
            sprintf('SELECT p FROM %s p WHERE p.series = :id', Part::class),
            sprintf('SELECT pm FROM %s pm INNER JOIN pm.part p WHERE p.series = :id', PartMetadata::class),
        ] as $dql) {
            $rows[] = $this->getEntityManager()->createQuery($dql)->setParameter('id', $series->getId())->setHint(Query::HINT_REFRESH, true)->getResult();
        }

        return $rows[0] !== [];
    }

    /**
     * The series of a library that are on the disk, by title.
     *
     * @param ?list<int> $ids only these ones
     *
     * @return list<int>
     */
    public function findSeriesIds(Library $library, ?array $ids = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('s.id')
            ->from(Series::class, 's')
            ->andWhere('s.library = :library')
            ->andWhere('s.state = :state')
            ->setParameter('library', $library->getId())
            ->setParameter('state', DiskState::Present)
            ->addOrderBy('s.title', \SortDirection::Ascending);
        if ($ids !== null) {
            $qb->andWhere('s.id IN (:ids)')->setParameter('ids', $ids);
        }

        return $qb->getQuery()->getSingleColumnResult();
    }

    /**
     * The series of a library that the automatic match did not find count as never looked for. Not the ones whose match
     * an admin removed.
     */
    public function forgetTries(Library $library): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(SeriesMetadata::class, 'm')
            ->set('m.matchTried', 'NULL')
            ->andWhere('m.matchManual = false')
            ->andWhere(sprintf('m.series IN (SELECT s.id FROM %s s WHERE s.library = :library AND s.mangabakaId IS NULL)', Series::class))
            ->setParameter('library', $library->getId())
            ->getQuery()
            ->execute();
    }

    /**
     * The series of a library that are on the disk and have no match, and that the automatic one never looked for.
     *
     * @return list<int>
     */
    public function findUntriedSeriesIds(Library $library): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s.id')
            ->from(Series::class, 's')
            ->leftJoin(SeriesMetadata::class, 'm', Join::ON, 'm.series = s')
            ->andWhere('s.library = :library')
            ->andWhere('s.state = :state')
            ->andWhere('s.mangabakaId IS NULL')
            ->andWhere('m.matchTried IS NULL')
            ->setParameter('library', $library->getId())
            ->setParameter('state', DiskState::Present)
            ->addOrderBy('s.title', \SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult();
    }
}
