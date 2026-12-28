<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\ReadingMode;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/series: the same change to several series.
 */
readonly class SeriesBulkInput
{
    /**
     * @param list<int> $series ids
     */
    public function __construct(
        public ReadingMode $readingMode,

        #[Assert\Count(min: 1, max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public array       $series = [],
    ) {
    }
}
