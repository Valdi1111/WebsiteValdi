<?php

namespace App\CoreBundle\Model\Metadata;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the PUT that matches a series with one of MangaBaka, or removes its match.
 */
readonly class MetadataMatchInput
{
    public function __construct(
        /** The id of the series on MangaBaka, null for no match */
        #[Assert\Range(min: 1, max: 2147483647)]
        public ?int $mangabakaId,
    ) {
    }
}
