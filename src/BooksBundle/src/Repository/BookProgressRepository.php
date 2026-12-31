<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Shelf;
use App\CoreBundle\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BookProgress>
 *
 * @method BookProgress|null find($id, $lockMode = null, $lockVersion = null)
 * @method BookProgress|null findOneBy(array $criteria, array $orderBy = null)
 * @method BookProgress[]    findAll()
 * @method BookProgress[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class BookProgressRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BookProgress::class);
    }

    /**
     * The reading progress of a user in a book, if any. Book and user are the primary key, so at most one row
     * matches and there is nothing to sort.
     */
    public function findByBookAndUser(Book $book, User $user): ?BookProgress
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.book = :book')
            ->andWhere('p.user = :user')
            ->setParameter('book', $book)
            ->setParameter('user', $user)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * The books of every library the user has begun or finished, the ones read last first. The ones marked as read
     * without being opened have no date and come last. Without the entities: only the first ones are shown.
     *
     * @param ?Shelf $shelf only its books
     *
     * @return list<array{id: int, url: string, shelf: ?int, library: int, fraction: float, lastRead: ?\DateTimeInterface}>
     */
    public function findBegun(User $user, ?Shelf $shelf = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->select('b.id', 'b.url', 'IDENTITY(b.shelf) AS shelf', 'IDENTITY(b.library) AS library', 'p.fraction', 'p.lastRead')
            ->innerJoin('p.book', 'b')
            ->andWhere('p.user = :user')
            ->andWhere('p.fraction > 0')
            ->andWhere('b.library IS NOT NULL')
            ->setParameter('user', $user)
            ->addOrderBy('p.lastRead', \SortDirection::Descending)
            ->addOrderBy('b.id', \SortDirection::Descending);
        if ($shelf !== null) {
            $qb->andWhere('b.shelf = :shelf')->setParameter('shelf', $shelf);
        }

        return $qb->getQuery()->getArrayResult();
    }
}
