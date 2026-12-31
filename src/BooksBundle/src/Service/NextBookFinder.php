<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\Release\NewVolumeFinder;

/**
 * The book to read after another one, in the same group of the page of its shelf (BookFolderGrouper), or of "Not in
 * shelves" for a book in no shelf.
 *
 * It is the one with the lowest volume number above the number of the book. The books whose file names differ only from
 * the number on ("Saga - LN 01", "Saga - LN 02 - The Sea") are a series, and go by that number, since their titles can
 * count in another way. A folder can hold two series: the one that has the number of the book too is not the one of the
 * book.
 *
 * For a book without a number, and after the last volume, it is the book that follows by file name, in natural order:
 * "LN EX" after "LN 05". But no volume follows the last one that way: it would be a lower one, or another edition.
 */
class NextBookFinder
{
    public function __construct(
        private readonly BookRepository $books,
        private readonly BookFolderGrouper $grouper,
    ) {
    }

    /**
     * @param list<Book>|null $loaded books in memory already, with at least all the ones of the shelf of this one; null
     *                                reads them
     */
    public function find(Book $book, ?array $loaded = null): ?Book
    {
        $shelf = $book->getShelf();
        // The books right in the folder of the library are not a series
        if ($shelf === null && substr_count((string) $book->getUrl(), '/') < 2) {
            return null;
        }
        $books = match (true) {
            $loaded !== null => array_values(array_filter($loaded, static fn (Book $other): bool => $other->getShelf() === $shelf && $other->getLibrary() === $book->getLibrary())),
            $shelf === null => $this->books->findNotInShelves($book->getLibrary()),
            default => $this->books->findByShelf($shelf),
        };
        $group = array_find(
            $this->grouper->group($books, $shelf?->getPath() ?? '/', null),
            static fn (array $group): bool => in_array($book, $group['books'], true),
        )['books'] ?? [];
        usort($group, static fn (Book $a, Book $b): int => strnatcasecmp((string) $a->getUrl(), (string) $b->getUrl()));

        $number = self::number($book);
        $series = self::series($book);
        $following = null;
        if ($number !== null) {
            $sameNumber = array_filter($group, static fn (Book $other): bool => self::number($other) == $number);
            $otherSeries = array_diff(array_filter(array_map(self::series(...), $sameNumber)), [$series]);
            $lowest = null;
            foreach ($group as $other) {
                $theirs = self::series($other);
                if (in_array($theirs, $otherSeries, true)) {
                    continue;
                }
                $sameSeries = $series !== null && $theirs === $series;
                $otherNumber = $sameSeries ? self::fileNumber($other) : self::number($other);
                if (
                    $otherNumber !== null
                    && $otherNumber > ($sameSeries ? self::fileNumber($book) : $number)
                    && ($lowest === null || $otherNumber < $lowest)
                ) {
                    $lowest = $otherNumber;
                    $following = $other;
                }
            }
        }
        if ($following === null) {
            $position = array_search($book, $group, true);
            $following = $position === false ? null : $group[$position + 1] ?? null;
            if ($number !== null && $following !== null && self::number($following) !== null) {
                return null;
            }
        }

        return $following;
    }

    /**
     * The book, or the first one after it that the user has not finished.
     *
     * @param array<int, int> $finished ids, by id
     * @param list<Book>      $books    with every book of its shelf
     */
    public function notFinished(?Book $book, array $finished, array $books): ?Book
    {
        $seen = [];
        while ($book !== null && isset($finished[$book->getId()])) {
            // After a book without a number, the next one by file name can be a lower volume
            if (isset($seen[$book->getId()])) {
                return null;
            }
            $seen[$book->getId()] = true;
            $book = $this->find($book, $books);
        }

        return $book;
    }

    /**
     * Part and volume, from the title or the file name, else from the metadata of the series
     *
     * @return array{int, float}|null
     */
    private static function number(Book $book): ?array
    {
        $metadata = $book->getBookMetadata();

        return NewVolumeFinder::numberOf((string) $metadata?->getTitle(), (string) $book->getUrl())
            ?? ($metadata?->getSeriesIndex() === null ? null : [1, (float) $metadata->getSeriesIndex()]);
    }

    /**
     * @return array{int, float}|null
     */
    private static function fileNumber(Book $book): ?array
    {
        return NewVolumeFinder::numberOf('', (string) $book->getUrl());
    }

    /**
     * What the volumes of a series have in common: the file name before the number, and the part, for the file names
     * that start again from 1 in each part. Null when the file name has no number.
     */
    private static function series(Book $book): ?string
    {
        $path = NewVolumeFinder::pathBeforeNumber((string) $book->getUrl());

        return $path === null ? null : self::number($book)[0] . $path;
    }
}
