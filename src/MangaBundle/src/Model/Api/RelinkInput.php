<?php

namespace App\MangaBundle\Model\Api;

/**
 * Body of POST /api/libraries/{library}/parts/{part}/relink and /series/{series}/relink.
 */
readonly class RelinkInput
{
    public function __construct(
        /** The id of the part, or of the series, that is there now */
        public int $target,
    ) {
    }
}
