<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\PartKind;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/parts: the same change to several parts.
 */
readonly class PartsBulkInput
{
    /**
     * @param list<int> $parts ids
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public array     $parts = [],

        /** Null: each part keeps its own */
        public ?PartKind $kind = null,

        /** Null: each part stays as it is */
        public ?bool     $counted = null,
    ) {
    }
}
