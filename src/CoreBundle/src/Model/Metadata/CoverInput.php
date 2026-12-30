<?php

namespace App\CoreBundle\Model\Metadata;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the PUT that gives a series, or a part of one, a cover of MangaBaka.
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
