<?php

namespace App\BooksBundle\Model;

/**
 * What RanobeDB says of a series. Its description is not here: it is often about the prizes the novel won.
 *
 * @phpstan-type Volume array{title: string, latin: ?string, place: int, date: ?int} `latin`: the title in Latin letters, when
 *               it is not the English one. `place`: its number among the volumes of the series. `date`: the one of the English
 *               release, also a future one, as RanobeDB writes it: 20261226, with 99 for a day or a month not known yet. Null
 *               for a volume without one
 */
final readonly class RanobeDbSeries
{
    /**
     * @param string                                $name      $title, else the original one
     * @param ?string                               $title     the English one, else the one in Latin letters, null for a series
     *                                                          that has neither
     * @param list<string>                          $titles    every title, also the main one
     * @param ?int                                  $anilistId its entry on AniList, the one of the novel
     * @param list<Volume>                          $volumes   the main volumes in every language, in order
     * @param ?string                               $status    "ongoing", "completed", "hiatus", "stalled" or "cancelled", null
     *                                                          when it is not known
     * @param list<array{id: int, relation: string}> $related  the other series of the saga: "side story", "prequel"...
     */
    public function __construct(
        public int     $id,
        public string  $name,
        public ?string $title,
        public array   $titles,
        public ?int    $anilistId,
        public array   $volumes,
        public ?string $status = null,
        public array   $related = [],
    ) {
    }
}
