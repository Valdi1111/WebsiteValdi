<?php

namespace App\MangaBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\MangaBundle\Entity\ListLink;
use App\MangaBundle\Entity\ListManga;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Model\PartKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ListLink>
 *
 * @method ListLink|null find($id, $lockMode = null, $lockVersion = null)
 * @method ListLink|null findOneBy(array $criteria, array $orderBy = null)
 * @method ListLink[]    findAll()
 * @method ListLink[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ListLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ListLink::class);
    }

    public function findByEntry(ListManga $entry): ?ListLink
    {
        return $this->findOneBy(['id' => $entry->getId(), 'tracker' => $entry->getTracker()]);
    }

    /**
     * The series and the shelves the entries of a tracker are linked to, with how much they hold, without the series
     * that are missing on the disk or in no library.
     *
     * @param ?int $id only this entry
     *
     * @return list<array{id: int, seriesId: ?int, seriesTitle: ?string, seriesLibraryId: ?int, shelfId: ?int, shelfName: ?string, shelfLibraryId: ?int, volumes: int, chapters: int, books: int}>
     */
    public function findTargets(string $tracker, ?int $id = null): array
    {
        $parts = sprintf('(SELECT COUNT(%%1$s.id) FROM %s %%1$s WHERE %%1$s.series = l.series AND %%1$s.missing = :missing AND %%1$s.kind = :%%2$s) AS %%2$s', Part::class);
        $qb = $this->createQueryBuilder('l')
            ->select('l.id', 'se.id AS seriesId', 'se.title AS seriesTitle', 'IDENTITY(se.library) AS seriesLibraryId', 'sh.id AS shelfId', 'sh.name AS shelfName', 'IDENTITY(sh.library) AS shelfLibraryId')
            ->addSelect(sprintf($parts, 'v', 'volumes'), sprintf($parts, 'c', 'chapters'))
            ->addSelect(sprintf('(SELECT COUNT(b.id) FROM %s b WHERE b.shelf = l.shelf) AS books', Book::class))
            ->leftJoin('l.series', 'se')
            ->leftJoin('l.shelf', 'sh')
            ->andWhere('l.tracker = :tracker')
            ->andWhere('(se.missing = :missing AND se.library IS NOT NULL) OR sh.id IS NOT NULL')
            ->setParameter('tracker', $tracker)
            ->setParameter('missing', false)
            ->setParameter('volumes', PartKind::Volume)
            ->setParameter('chapters', PartKind::Chapter);
        if ($id !== null) {
            $qb->andWhere('l.id = :id')->setParameter('id', $id);
        }

        return $qb->getQuery()->getArrayResult();
    }
}
