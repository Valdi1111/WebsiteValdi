<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/series/{series}/cover, and of the same address of a part.
 */
readonly class CoverInput
{
    public function __construct(
        /** The id of one of the covers of MangaBaka */
        #[Assert\PositiveOrZero]
        public int $cover,
    ) {
    }
}
