<?php

namespace App\BooksBundle\Model;

use App\BooksBundle\Entity\ShelfSeries;

/**
 * A series of a shelf with the books that belong to it (ShelfSeriesSorter).
 */
final readonly class SortedSeries
{
    /**
     * @param list<int>                                $bookIds         by volume, then the ones that are none of its volumes
     * @param array<int, int>                          $volumes         which volume of ShelfSeries::getVolumes() a book is, by
     *                                                                  its id: not the ones that are none
     * @param int                                      $owned           the volumes that have a book
     * @param int                                      $total           the volumes that are out in English, and the owned ones
     * @param list<array{title: string, date: string}> $newVolumes      NewVolumeFinder::find(), as the next two
     * @param list<array{title: string, date: string}> $skippedVolumes
     * @param list<array{title: string, date: string}> $upcomingVolumes
     */
    public function __construct(
        public ShelfSeries $series,
        public array       $bookIds,
        public array       $volumes,
        public int         $owned,
        public int         $total,
        public array       $newVolumes,
        public array       $skippedVolumes,
        public array       $upcomingVolumes,
    ) {
    }
}
