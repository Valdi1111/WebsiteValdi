<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\PartKind;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/parts/{part}.
 */
readonly class PartInput
{
    public function __construct(
        public PartKind $kind,

        /** Null for a part without a number: its name is shown instead */
        #[Assert\PositiveOrZero]
        public ?float   $number = null,

        /** Its place in the series, from 1; null for the automatic order */
        #[Assert\Positive]
        public ?int     $fixedPosition = null,
    ) {
    }
}
