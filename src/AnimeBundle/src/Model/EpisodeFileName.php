<?php

namespace App\AnimeBundle\Model;

/**
 * A file name split around its last "marker + number" token (see EpisodeNumberCalculator::parseFileName()):
 * "Show_Ep_13_SUB_ITA.mp4" = head "Show_", marker "Ep", separator "_", number "13", tail "_SUB_ITA.mp4".
 */
readonly class EpisodeFileName
{
    public function __construct(
        public string $head,
        public string $marker,
        public string $separator,
        public string $number,
        public string $tail,
    ) {
    }

    /**
     * The name without its number, byte for byte: two names with the same scheme differ only in the episode number.
     */
    public function scheme(): string
    {
        return $this->head . "\0" . $this->marker . "\0" . $this->separator . "\0" . $this->tail;
    }
}
