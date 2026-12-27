<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/parts/{part}/progress.
 */
readonly class ProgressInput
{
    public function __construct(
        #[Assert\Positive]
        public int   $page = 1,

        /** The user is at the last page */
        public bool  $finished = false,

        /** How much of the page is above the screen, for the vertical mode */
        #[Assert\Range(min: 0, max: 1)]
        public float $offset = 0,
    ) {
    }
}
