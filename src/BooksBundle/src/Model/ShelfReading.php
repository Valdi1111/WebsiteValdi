<?php

namespace App\BooksBundle\Model;

/**
 * What RanobeDB answered for the series of a shelf (ShelfReleaseUpdater).
 */
final readonly class ShelfReading
{
    /**
     * @param ?RanobeDbSeries                        $main      null when none has the name of the shelf, or RanobeDB does not
     *                                                          have the one it is linked to
     * @param bool                                   $isCertain false when the main one may be the series of another shelf: no
     *                                                          admin chose it, and its titles are not the name of this one
     * @param list<array{id: int, relation: string}> $related   the ones of the main one, none when it is not certain
     * @param array<int, RanobeDbSeries>             $others    the ones that could be read, by id: the related ones, and the
     *                                                          ones that an admin chose for the sub-folders
     * @param bool                                   $hasErrors RanobeDB answered with an error for another one
     */
    public function __construct(
        public ?RanobeDbSeries $main,
        public bool            $isCertain = false,
        public array           $related = [],
        public array           $others = [],
        public bool            $hasErrors = false,
    ) {
    }

    /**
     * The main series, null when it is not certain.
     */
    public function certain(): ?RanobeDbSeries
    {
        return $this->isCertain ? $this->main : null;
    }
}
