<?php

namespace App\BooksBundle\Model;

/**
 * Orders of the "All books" list (GET /books/all?sort=). Each has a natural direction, used when the request does not
 * give one: the newest or most read first for the dates and the progress, A to Z for the texts.
 */
enum BookListSort: string
{
    /** The book read most recently, or added most recently when it was never read (the default) */
    case Recent = 'recent';
    /** The date the book was registered */
    case Added = 'added';
    case Title = 'title';
    /** Authors, then series and volume; books without an author last */
    case Author = 'author';
    /** Series and volume number; books without a series last */
    case Series = 'series';
    /** The current user's reading progress */
    case Progress = 'progress';
    /** The path of the file in the library, as the folders order it */
    case Path = 'path';

    public function defaultDirection(): \SortDirection
    {
        return match ($this) {
            self::Recent, self::Added, self::Progress => \SortDirection::Descending,
            self::Title, self::Author, self::Series, self::Path => \SortDirection::Ascending,
        };
    }
}
