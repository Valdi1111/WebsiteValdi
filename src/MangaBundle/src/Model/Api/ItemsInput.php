<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/libraries/{library}/removal, remove and ignore.
 */
readonly class ItemsInput
{
    /**
     * @param list<int> $series ids
     * @param list<int> $parts  ids
     */
    public function __construct(
        #[Assert\Count(max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public array $series = [],

        #[Assert\Count(max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public array $parts = [],

        /** Only for remove: deletes the files from the disk too */
        public bool  $files = false,
    ) {
    }
}
