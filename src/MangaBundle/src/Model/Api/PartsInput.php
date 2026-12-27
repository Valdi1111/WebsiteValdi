<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/parts/mark-read and mark-unread.
 */
readonly class PartsInput
{
    /**
     * @param list<int> $parts ids
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public array $parts = [],
    ) {
    }
}
