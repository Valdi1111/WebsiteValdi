<?php

namespace App\MangaBundle\Repository;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\LibrarySummary;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Library>
 *
 * @method Library|null find($id, $lockMode = null, $lockVersion = null)
 * @method Library|null findOneBy(array $criteria, array $orderBy = null)
 * @method Library[]    findAll()
 * @method Library[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class LibraryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Library::class);
    }

    /**
     * Every library by name, in one query.
     *
     * @return list<LibrarySummary>
     */
    public function findSummaries(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('l.id', 'l.name', 'l.basePath')
            ->addSelect(sprintf('(SELECT COUNT(s.id) FROM %s s WHERE s.library = l AND s.state = :present) AS seriesCount', Series::class))
            ->setParameter('present', DiskState::Present)
            ->addOrderBy('l.name', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): LibrarySummary => new LibrarySummary($row['id'], $row['name'], (int) $row['seriesCount'], $row['basePath']), $rows);
    }
}
