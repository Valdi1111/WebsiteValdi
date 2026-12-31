<?php

namespace App\BooksBundle\Model;

/**
 * What RanobeDB says of a series. Its description is not here: it is often about the prizes the novel won.
 */
final readonly class RanobeDbSeries
{
    /**
     * @param ?string                                $title     the English one, else the one in Latin letters, null for a series
     *                                                          that has neither
     * @param list<string>                           $titles    every title, also the main one
     * @param ?int                                   $anilistId its entry on AniList, the one of the novel
     * @param list<array{title: string, date: int}> $volumes   the main volumes that have an English release, also a future
     *                                                          one, in order. `date` as RanobeDB writes it: 20261226, with
     *                                                          99 for a day or a month not known yet
     */
    public function __construct(
        public int     $id,
        public ?string $title,
        public array   $titles,
        public ?int    $anilistId,
        public array   $volumes,
    ) {
    }
}
