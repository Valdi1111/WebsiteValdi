<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/series/mark-read and mark-unread.
 */
readonly class SeriesIdsInput
{
    /**
     * @param list<int> $series ids
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public array $series = [],
    ) {
    }
}
