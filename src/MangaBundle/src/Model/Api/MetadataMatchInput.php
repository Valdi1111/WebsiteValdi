<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/series/{series}/match.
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
