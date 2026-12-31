<?php

namespace App\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Model\Api\BookListQuery;
use App\BooksBundle\Model\BookListSort;
use App\BooksBundle\Model\BookReadStatus;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\MetadataFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Book>
 *
 * @method Book|null find($id, $lockMode = null, $lockVersion = null)
 * @method Book|null findOneBy(array $criteria, array $orderBy = null)
 * @method Book[]    findAll()
 * @method Book[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class BookRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Book::class);
    }

    /**
     * Books of the library with their metadata and the progress of one user. The progress is joined with the user in
     * the join condition, so a book that only other users have read is still listed, without their progress.
     */
    private function libraryBooks(Library $library, User $user): QueryBuilder
    {
        return $this->createQueryBuilder('b')
            ->leftJoin('b.bookMetadata', 'bm')
            ->leftJoin('b.bookProgresses', 'bp', Join::WITH, 'bp.user = :user')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library)
            ->setParameter('user', $user);
    }

    /**
     * One page of the "All books" list: searched, filtered and sorted as the query asks. The filters of the metadata are
     * about the shelf of a book.
     *
     * @return array{books: Book[], books_count: int, total_count: int, missing_count: int} `books_count` counts the books
     *         that match, `total_count` every book of the library, `missing_count` the ones without file
     */
    public function search(Library $library, User $user, BookListQuery $query, MetadataFilter $metadata = new MetadataFilter()): array
    {
        $filtered = $this->libraryBooks($library, $user);
        $this->applyFilters($filtered, $query);
        if (!$metadata->isEmpty()) {
            $filtered->innerJoin(ShelfMetadata::class, 'sm', Join::ON, 'sm.shelf = b.shelf');
            $metadata->apply($filtered, 'sm');
        }
        $all = $this->createQueryBuilder('b')
            ->select('COUNT(b.id)')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library);

        $page = (clone $filtered)
            // The metadata is the inverse side of a one-to-one: without the fetch join it is loaded book by book
            ->addSelect('bm')
            ->setFirstResult($query->offset)
            ->setMaxResults($query->limit);
        $this->applySort($page, $query->sort, $query->direction());

        return [
            'books' => $page->getQuery()->getResult(),
            'books_count' => (int) (clone $filtered)
                ->select('COUNT(DISTINCT b.id)')
                ->getQuery()
                ->getSingleScalarResult(),
            'total_count' => (int) $all->getQuery()->getSingleScalarResult(),
            'missing_count' => (int) $all
                ->andWhere('b.missing = :missing')
                ->setParameter('missing', true)
                ->getQuery()
                ->getSingleScalarResult(),
        ];
    }

    private function applyFilters(QueryBuilder $qb, BookListQuery $query): void
    {
        foreach ($query->terms() as $i => $term) {
            $qb->andWhere("(bm.title LIKE :term$i OR bm.creator LIKE :term$i OR bm.series LIKE :term$i OR b.url LIKE :term$i)")
                ->setParameter("term$i", '%' . addcslashes($term, '%_\\') . '%');
        }

        match ($query->status) {
            BookReadStatus::Unread => $qb->andWhere('bp.fraction IS NULL OR bp.fraction <= 0'),
            BookReadStatus::Reading => $qb->andWhere('bp.fraction > 0 AND bp.fraction < 1'),
            BookReadStatus::Read => $qb->andWhere('bp.fraction >= 1'),
            BookReadStatus::Missing => $qb->andWhere('b.missing = :missing')->setParameter('missing', true),
            null => null,
        };

        $this->filterByShelf($qb, $query->shelf);
    }

    /**
     * @param ?string $shelf an id, `none` for the books in no shelf, or null for all of them
     */
    private function filterByShelf(QueryBuilder $qb, ?string $shelf): void
    {
        if ($shelf === BookListQuery::SHELF_NONE) {
            $qb->andWhere('b.shelf IS NULL');
        } elseif ($shelf !== null) {
            $qb->andWhere('IDENTITY(b.shelf) = :shelf')
                ->setParameter('shelf', (int) $shelf);
        }
    }

    /**
     * No string literal in the DQL (LENGTH() = 0 for an empty text): compiling a literal quotes it through the
     * database connection, which the DQL tests do not have.
     *
     * The direction applies to the main key; books without the value (no title, author or series) stay last either way,
     * and the book id breaks the ties so that pages never overlap.
     */
    private function applySort(QueryBuilder $qb, BookListSort $sort, \SortDirection $direction): void
    {
        $asc = \SortDirection::Ascending;
        switch ($sort) {
            case BookListSort::Recent:
                $qb->addSelect('COALESCE(bp.lastRead, b.created) AS HIDDEN sortRecent')
                    ->addOrderBy('sortRecent', $direction);
                break;
            case BookListSort::Added:
                $qb->addOrderBy('b.created', $direction);
                break;
            case BookListSort::Title:
                $qb->addSelect('CASE WHEN bm.title IS NULL OR LENGTH(bm.title) = 0 THEN 1 ELSE 0 END AS HIDDEN sortNoTitle')
                    ->addOrderBy('sortNoTitle', $asc)
                    ->addOrderBy('bm.title', $direction)
                    ->addOrderBy('b.url', $direction);
                break;
            case BookListSort::Author:
                $qb->addSelect("CASE WHEN bm.creator IS NULL OR LENGTH(bm.creator) = 0 THEN 1 ELSE 0 END AS HIDDEN sortNoAuthor")
                    ->addOrderBy('sortNoAuthor', $asc)
                    ->addOrderBy('bm.creator', $direction)
                    ->addOrderBy('bm.series', $direction)
                    ->addOrderBy('bm.seriesIndex', $direction)
                    ->addOrderBy('bm.title', $direction);
                break;
            case BookListSort::Series:
                $qb->addSelect("CASE WHEN bm.series IS NULL OR LENGTH(bm.series) = 0 THEN 1 ELSE 0 END AS HIDDEN sortNoSeries")
                    ->addOrderBy('sortNoSeries', $asc)
                    ->addOrderBy('bm.series', $direction)
                    ->addOrderBy('bm.seriesIndex', $direction)
                    ->addOrderBy('bm.title', $direction);
                break;
            case BookListSort::Progress:
                $qb->addSelect('COALESCE(bp.fraction, 0) AS HIDDEN sortProgress')
                    ->addSelect('COALESCE(bp.lastRead, b.created) AS HIDDEN sortRecent')
                    ->addOrderBy('sortProgress', $direction)
                    ->addOrderBy('sortRecent', $direction);
                break;
            case BookListSort::Path:
                $qb->addOrderBy('b.url', $direction);
                break;
        }
        $qb->addOrderBy('b.id', $direction);
    }

    /**
     * Books of a shelf with their metadata, by path
     *
     * @return Book[]
     */
    public function findByShelf(Shelf $shelf): array
    {
        return $this->createQueryBuilder('b')
            ->addSelect('bm')
            ->leftJoin('b.bookMetadata', 'bm')
            ->andWhere('b.shelf = :shelf')
            ->setParameter('shelf', $shelf)
            ->addOrderBy('b.url', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Books of the library that are in no shelf, with their metadata, by path
     *
     * @return Book[]
     */
    public function findNotInShelves(Library $library): array
    {
        return $this->createQueryBuilder('b')
            ->addSelect('bm')
            ->leftJoin('b.bookMetadata', 'bm')
            ->andWhere('b.library = :library')
            ->andWhere('b.shelf IS NULL')
            ->setParameter('library', $library)
            ->addOrderBy('b.url', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * One row per book of the library, without hydrating the books, for the shelf summaries: the shelf, the path,
     * the date it was added, its title, its cover, whether its file is missing and the progress of the user. Ordered by
     * path.
     *
     * @return list<array{shelfId: ?int, id: int, url: string, created: \DateTimeInterface, title: ?string, cover: ?bool, coverVersion: ?string, missing: bool, fraction: ?float, lastRead: ?\DateTimeInterface}>
     */
    public function shelfStatistics(Library $library, User $user): array
    {
        return $this->libraryBooks($library, $user)
            ->select('IDENTITY(b.shelf) AS shelfId', 'b.id', 'b.url', 'b.created', 'bm.title', 'bm.cover', 'bm.coverVersion', 'b.missing', 'bp.fraction', 'bp.lastRead')
            ->addOrderBy('b.url', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Ids of the books whose metadata declare a cover (a stored cover entry), every library, in id order: the books
     * that have cover thumbnails (books:covers:warmup).
     *
     * @return list<int>
     */
    public function findIdsWithCover(): array
    {
        return array_map(intval(...), $this->createQueryBuilder('b')
            ->select('b.id')
            ->innerJoin('b.bookMetadata', 'bm')
            ->andWhere('bm.cover = :cover')
            ->setParameter('cover', true)
            ->orderBy('b.id', \SortDirection::Ascending)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * The ids of the books of the library by path: all of them, or some, or the ones of a shelf (`none`: in no shelf).
     *
     * @param ?list<int> $ids
     *
     * @return list<int>
     */
    public function findIds(Library $library, ?array $ids, ?string $shelf): array
    {
        $qb = $this->createQueryBuilder('b')
            ->select('b.id')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library)
            ->orderBy('b.url', \SortDirection::Ascending);
        if ($ids !== null) {
            $qb->andWhere('b.id IN (:ids)')
                ->setParameter('ids', $ids);
        }
        $this->filterByShelf($qb, $shelf);

        return array_map(intval(...), $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * @param Library $library
     * @return string[]
     */
    public function getRegisteredPaths(Library $library): array
    {
        return $this->createQueryBuilder('b')
            ->select('b.url')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * The id and the path of every book of the library, and whether its file was missing at the last look, without
     * hydrating the books, for the check of their files.
     *
     * @return list<array{id: int, url: string, missing: bool}>
     */
    public function getFilePaths(Library $library): array
    {
        return $this->createQueryBuilder('b')
            ->select('b.id', 'b.url', 'b.missing')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library)
            ->orderBy('b.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @param list<int> $ids
     */
    public function setMissing(array $ids, bool $missing): void
    {
        if ($ids !== []) {
            $this->getEntityManager()
                ->createQuery('UPDATE ' . Book::class . ' b SET b.missing = :missing WHERE b.id IN (:ids)')
                ->setParameter('missing', $missing)
                ->setParameter('ids', $ids)
                ->execute();
        }
    }

    /**
     * What tells which file a book can be now (BookRelinker), for every book of the library, without hydrating them.
     *
     * @return list<array{id: int, url: string, title: ?string, identifier: ?string}>
     */
    public function getRelinkKeys(Library $library): array
    {
        return $this->createQueryBuilder('b')
            ->select('b.id', 'b.url', 'bm.title', 'bm.identifier')
            ->leftJoin('b.bookMetadata', 'bm')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The book of a file. The query also finds the one of "/saga/Vol 1.epub" for "/Saga/Vol 1.epub", as in getWithPath().
     */
    public function findByPath(Library $library, string $path): ?Book
    {
        return array_find($this->findBy(['library' => $library, 'url' => $path]), static fn (Book $book): bool => $book->getUrl() === $path);
    }

    /**
     * Books of the library below a folder ("/Overlord/Vol 1.epub" and "/Overlord/Part 2/Vol 1.epub" for "/Overlord"),
     * with their metadata and their shelf, by path.
     *
     * The query only narrows them down: the collation of the column ignores letter case and accents, so its LIKE also
     * finds the books of "/overlord", which is another folder on disk. The exact prefix is checked here.
     *
     * @return list<Book>
     */
    public function getWithPath(Library $library, string $path): array
    {
        $books = $this->createQueryBuilder('b')
            // Without the fetch joins the metadata (the inverse side of a one-to-one) and the shelf are loaded book by book
            ->addSelect('bm', 's')
            ->leftJoin('b.bookMetadata', 'bm')
            ->leftJoin('b.shelf', 's')
            ->andWhere('b.library = :library')
            ->andWhere('b.url LIKE :path')
            ->setParameter('library', $library)
            ->setParameter('path', addcslashes($path, '%_\\') . '/%')
            ->addOrderBy('b.url', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return array_values(array_filter($books, static fn (Book $book): bool => str_starts_with((string) $book->getUrl(), $path . '/')));
    }

    /**
     * The shelves with a book the user has not finished.
     *
     * @return list<int>
     */
    public function findShelvesLeft(User $user): array
    {
        return array_map(intval(...), $this->createQueryBuilder('b')
            ->select('DISTINCT IDENTITY(b.shelf)')
            ->leftJoin('b.bookProgresses', 'bp', Join::WITH, 'bp.user = :user')
            ->andWhere('b.shelf IS NOT NULL')
            ->andWhere('bp.fraction IS NULL OR bp.fraction < 1')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * Some books, all the ones of some shelves and all the ones in no shelf of some libraries, with their metadata and
     * their shelf, by path.
     *
     * @param list<int> $ids
     * @param list<int> $shelves
     * @param list<int> $libraries
     *
     * @return array<int, Book> by id
     */
    public function findTogether(array $ids, array $shelves, array $libraries): array
    {
        return $this->createQueryBuilder('b', 'b.id')
            ->addSelect('bm', 's')
            ->leftJoin('b.bookMetadata', 'bm')
            ->leftJoin('b.shelf', 's')
            ->andWhere('b.id IN (:ids) OR b.shelf IN (:shelves) OR (b.shelf IS NULL AND b.library IN (:libraries))')
            ->setParameter('ids', $ids)
            ->setParameter('shelves', $shelves)
            ->setParameter('libraries', $libraries)
            ->addOrderBy('b.url', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The last books added to a library with their metadata, the newest first.
     *
     * @return list<Book>
     */
    public function findRecentlyAdded(Library $library, int $limit): array
    {
        return $this->createQueryBuilder('b')
            ->addSelect('bm')
            ->leftJoin('b.bookMetadata', 'bm')
            ->andWhere('b.library = :library')
            ->setParameter('library', $library)
            ->addOrderBy('b.created', \SortDirection::Descending)
            ->addOrderBy('b.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
