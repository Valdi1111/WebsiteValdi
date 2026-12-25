<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\LibrarySummary;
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
     * Every library by name with how many books and shelves it has, in one query.
     *
     * @return list<LibrarySummary>
     */
    public function findSummaries(): array
    {
        $rows = $this->createQueryBuilder('l')
            ->select('l.id', 'l.name', 'l.basePath')
            ->addSelect(sprintf('(SELECT COUNT(b.id) FROM %s b WHERE b.library = l) AS booksCount', Book::class))
            ->addSelect(sprintf('(SELECT COUNT(s.id) FROM %s s WHERE s.library = l) AS shelvesCount', Shelf::class))
            ->addOrderBy('l.name', \SortDirection::Ascending)
            ->addOrderBy('l.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): LibrarySummary => new LibrarySummary(
            id: $row['id'],
            name: $row['name'],
            booksCount: (int) $row['booksCount'],
            shelvesCount: (int) $row['shelvesCount'],
            basePath: $row['basePath'],
        ), $rows);
    }

    /**
     * How many books and shelves a library has, read from the database now (LibraryManager::delete()).
     *
     * @return array{int, int}
     */
    public function countContent(Library $library): array
    {
        $count = fn (string $entity): int => (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from($entity, 'e')
            ->andWhere('e.library = :library')
            ->setParameter('library', $library)
            ->getQuery()
            ->getSingleScalarResult();

        return [$count(Book::class), $count(Shelf::class)];
    }
}
