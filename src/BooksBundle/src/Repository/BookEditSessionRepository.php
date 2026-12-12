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
    /** Length of the section_href column of the anchors (TextAnchorTrait), in characters */
    public const int MAX_SECTION_HREF_LENGTH = 255;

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
     * After a Save that renamed (or moved) files: the bookmarks, notes and saved positions of every user whose anchor
     * names one of those files as its section (section_href, README §5.9) name its new path. One UPDATE per table,
     * whatever the number of renames: a CASE gives each old name its new one, so files that swapped their names, or
     * were renamed one after the other (a to b, b to c), each get the right one; one UPDATE per rename would move
     * them twice.
     *
     * A new name longer than the column (MAX_SECTION_HREF_LENGTH characters; a path may have 1024 bytes) is left
     * out, so that its value does not fail the whole UPDATE under MySQL's strict mode: its anchors keep the old
     * name. The others are renamed, then the exception names the files left out (Save shows it as a warning).
     *
     * @param array<string, string> $renames name at the last save => new name (EpubWorkingCopy::getRenames())
     *
     * @return int how many rows changed
     *
     * @throws \RuntimeException after the others, when new names were too long for the anchors
     */
    public function renameSectionHrefs(Book $book, array $renames): int
    {
        $cases = [];
        $parameters = ['book' => $book->getId()];
        $index = 0;
        $tooLong = [];
        foreach ($renames as $from => $to) {
            if (mb_strlen(self::sectionHrefOf($to)) > self::MAX_SECTION_HREF_LENGTH) {
                $tooLong[] = $to;
                continue;
            }
            foreach (array_unique([(string) $from, self::sectionHrefOf((string) $from)]) as $old) {
                $cases[] = sprintf('WHEN x.sectionHref = :old%1$d THEN :new%1$d', $index);
                $parameters['old' . $index] = $old;
                $parameters['new' . $index] = self::sectionHrefOf($to);
                ++$index;
            }
        }
        $updated = 0;
        if ($cases !== []) {
            $olds = array_values(array_filter($parameters, static fn (string $key): bool => str_starts_with($key, 'old'), ARRAY_FILTER_USE_KEY));
            foreach ([BookBookmark::class, BookNote::class, BookProgress::class] as $class) {
                $query = $this->getEntityManager()->createQuery(sprintf(
                    'UPDATE %s x SET x.sectionHref = CASE %s ELSE x.sectionHref END WHERE x.book = :book AND x.sectionHref IN (:olds)',
                    $class,
                    implode(' ', $cases),
                ));
                foreach ($parameters as $name => $value) {
                    $query->setParameter($name, $value);
                }
                $query->setParameter('olds', $olds);
                $updated += (int) $query->execute();
            }
        }
        if ($tooLong !== []) {
            throw new \RuntimeException(sprintf(
                '%s longer than the %d characters an anchor can store%s.',
                count($tooLong) === 1 ? sprintf('the new path of "%s" is', $tooLong[0]) : sprintf('the new paths of "%s" are', implode('", "', $tooLong)),
                self::MAX_SECTION_HREF_LENGTH,
                $cases !== [] ? ' (the anchors of the other renamed files followed)' : '',
            ));
        }

        return $updated;
    }

    /**
     * The section_href the reader stores for an entry of the book: foliate takes it from the manifest href resolved
     * as a URL, then decodeURI(), which decodes every escape but those of reserved characters. The editor writes
     * hrefs with relativeHref(), so of the characters a file name may have, only "#" and "?" stay encoded.
     */
    public static function sectionHrefOf(string $entryName): string
    {
        return strtr($entryName, ['#' => '%23', '?' => '%3F']);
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
