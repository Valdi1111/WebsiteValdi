<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Entity\ShelfPart;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ShelfMetadata>
 *
 * @method ShelfMetadata|null find($id, $lockMode = null, $lockVersion = null)
 * @method ShelfMetadata|null findOneBy(array $criteria, array $orderBy = null)
 * @method ShelfMetadata[]    findAll()
 * @method ShelfMetadata[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ShelfMetadataRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ShelfMetadata::class);
    }

    /**
     * The metadata of a shelf, new ones when it has none yet: they are saved with the next flush.
     */
    public function findOrNew(Shelf $shelf): ShelfMetadata
    {
        $metadata = $this->find($shelf->getId());
        if ($metadata === null) {
            $metadata = new ShelfMetadata($shelf);
            $this->getEntityManager()->persist($metadata);
        }

        return $metadata;
    }

    /**
     * @param list<int> $ids of the shelves
     *
     * @return array<int, ShelfMetadata> by the id of the shelf
     */
    public function findByShelves(array $ids): array
    {
        $metadata = [];
        foreach ($ids === [] ? [] : $this->findBy(['shelf' => $ids]) as $row) {
            $metadata[(int) $row->getShelf()->getId()] = $row;
        }

        return $metadata;
    }

    /**
     * Reads a shelf again from the database, with its series, its sub-folders and its metadata: the same objects get what
     * others saved since they were read. For who waited for another site, right before a change: Doctrine writes only the
     * fields that change, so an edit of an admin would be half overwritten.
     *
     * @return bool false when the shelf is not there any more
     */
    public function reload(Shelf $shelf): bool
    {
        $rows = [];
        foreach ([
            sprintf('SELECT s, r FROM %s s LEFT JOIN s.series r WHERE s.id = :id', Shelf::class),
            sprintf('SELECT p FROM %s p WHERE p.shelf = :id', ShelfPart::class),
            sprintf('SELECT m FROM %s m WHERE m.shelf = :id', ShelfMetadata::class),
        ] as $dql) {
            $rows[] = $this->getEntityManager()->createQuery($dql)->setParameter('id', $shelf->getId())->setHint(Query::HINT_REFRESH, true)->getResult();
        }

        return $rows[0] !== [];
    }

    /**
     * The shelves of a library whose folder is there, by name.
     *
     * @param ?int $id only this one
     *
     * @return list<int>
     */
    public function findShelfIds(Library $library, ?int $id = null): array
    {
        $qb = $this->presentShelves($library);
        if ($id !== null) {
            $qb->andWhere('s.id = :id')->setParameter('id', $id);
        }

        return $qb->getQuery()->getSingleColumnResult();
    }

    /**
     * The ones that have no match, and that the automatic one never looked for.
     *
     * @return list<int>
     */
    public function findUntriedIds(Library $library): array
    {
        return $this->presentShelves($library)
            ->leftJoin(ShelfMetadata::class, 'm', Join::ON, 'm.shelf = s')
            ->andWhere('s.mangabakaId IS NULL')
            ->andWhere('m.matchTried IS NULL')
            ->getQuery()
            ->getSingleColumnResult();
    }

    private function presentShelves(Library $library): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s.id')
            ->from(Shelf::class, 's')
            ->andWhere('s.library = :library')
            ->andWhere('s.missing = :missing')
            ->setParameter('library', $library->getId())
            ->setParameter('missing', false)
            ->addOrderBy('s.name', \SortDirection::Ascending);
    }
}
