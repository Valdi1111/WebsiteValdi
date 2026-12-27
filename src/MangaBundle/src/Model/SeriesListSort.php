<?php

namespace App\MangaBundle\Model;

/**
 * Orders of the list of series (GET /api/libraries/{library}/series?sort=). Each has a natural direction, used when the request does not
 * give one.
 */
enum SeriesListSort: string
{
    /** The series read most recently, or added most recently when it was never read (the default) */
    case Recent = 'recent';
    /** When the last volume or chapter was found */
    case Updated = 'updated';
    case Title = 'title';

    public function defaultDirection(): \SortDirection
    {
        return match ($this) {
            self::Recent, self::Updated => \SortDirection::Descending,
            self::Title => \SortDirection::Ascending,
        };
    }
}
