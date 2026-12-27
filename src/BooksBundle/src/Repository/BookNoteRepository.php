<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\NoteListQuery;
use App\CoreBundle\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BookNote>
 *
 * @method BookNote|null find($id, $lockMode = null, $lockVersion = null)
 * @method BookNote|null findOneBy(array $criteria, array $orderBy = null)
 * @method BookNote[]    findAll()
 * @method BookNote[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class BookNoteRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BookNote::class);
    }

    /**
     * @return BookNote[]
     */
    public function findByBookAndUser(Book $book, User $user): array
    {
        return $this->createQueryBuilder('n')
            ->andWhere('n.book = :book')
            ->andWhere('n.user = :user')
            ->setParameter('book', $book)
            ->setParameter('user', $user)
            // The reader lists them in reading order, by CFI (the position in the book is not a column)
            ->orderBy('n.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The notes of a user in a library that match a search, without their texts: what BookNoteList needs to put them in
     * order before it reads the ones of a page.
     *
     * @return list<array{id: int, bookId: int|string, cfi: string}>
     */
    public function search(Library $library, User $user, NoteListQuery $query): array
    {
        $qb = $this->createQueryBuilder('n')
            ->select('n.id', 'IDENTITY(n.book) AS bookId', 'n.cfi')
            ->innerJoin('n.book', 'b')
            ->andWhere('b.library = :library')
            ->andWhere('n.user = :user')
            ->setParameter('library', $library)
            ->setParameter('user', $user);
        foreach ($query->terms() as $i => $term) {
            $qb->andWhere("(n.text LIKE :term$i OR n.note LIKE :term$i)")
                ->setParameter("term$i", '%' . addcslashes($term, '%_\\') . '%');
        }
        if ($query->color !== null) {
            $qb->andWhere('n.color = :color')
                ->setParameter('color', $query->color);
        }

        return $qb->getQuery()->getArrayResult();
    }

    public function countInLibrary(Library $library, User $user): int
    {
        return (int) $this->createQueryBuilder('n')
            ->select('COUNT(n.id)')
            ->innerJoin('n.book', 'b')
            ->andWhere('b.library = :library')
            ->andWhere('n.user = :user')
            ->setParameter('library', $library)
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Notes with their books and the metadata of those, by id, in no order
     *
     * @param list<int> $ids
     * @return array<int, BookNote>
     */
    public function findWithBooks(array $ids): array
    {
        return $this->createQueryBuilder('n', 'n.id')
            ->addSelect('b', 'bm')
            ->innerJoin('n.book', 'b')
            ->leftJoin('b.bookMetadata', 'bm')
            ->andWhere('n.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }
}
