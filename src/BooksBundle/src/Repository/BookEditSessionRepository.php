<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\BookProgress;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BookEditSession>
 *
 * @method BookEditSession|null find($id, $lockMode = null, $lockVersion = null)
 * @method BookEditSession|null findOneBy(array $criteria, array $orderBy = null)
 * @method BookEditSession[]    findAll()
 * @method BookEditSession[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class BookEditSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BookEditSession::class);
    }

    public function findForBook(Book $book): ?BookEditSession
    {
        return $this->findOneBy(['book' => $book]);
    }

    /**
     * Marks the session of the book as having changes to save. One UPDATE that touches only the flag and the time,
     * so writes running at the same moment (autosaves of two files) never overwrite each other's entity state.
     */
    public function markDirty(Book $book): void
    {
        $this->getEntityManager()
            ->createQuery('UPDATE ' . BookEditSession::class . ' s SET s.dirty = true, s.updated = :now WHERE s.book = :book')
            ->setParameter('now', new \DateTimeImmutable(), 'datetime_immutable')
            ->setParameter('book', $book->getId())
            ->execute();
    }

    /**
     * Ids of the books whose session has changes to save, in every library (a handful at most): one query for a
     * whole list of books.
     *
     * @return list<int>
     */
    public function findDirtyBookIds(): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.book) AS id')
            ->where('s.dirty = true')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Bookmarks, notes and saved positions of the book, of every user, that have no text anchor: they were saved
     * before the anchors existed and their book was not opened since. A change of the text before them moves them,
     * and the reader cannot find them again.
     *
     * @return array{bookmarks: int, notes: int, positions: int}
     */
    public function countWithoutAnchor(Book $book): array
    {
        $em = $this->getEntityManager();
        $count = static fn (string $dql): int => (int) $em->createQuery($dql)->setParameter('book', $book->getId())->getSingleScalarResult();

        return [
            'bookmarks' => $count('SELECT COUNT(b) FROM ' . BookBookmark::class . ' b WHERE b.book = :book AND b.sectionHref IS NULL'),
            'notes' => $count('SELECT COUNT(n) FROM ' . BookNote::class . ' n WHERE n.book = :book AND n.sectionHref IS NULL'),
            // COUNT(p) cannot count a composite key: the position is never null in the rows counted
            'positions' => $count('SELECT COUNT(p.position) FROM ' . BookProgress::class . ' p WHERE p.book = :book AND p.position IS NOT NULL AND p.sectionHref IS NULL'),
        ];
    }
}
