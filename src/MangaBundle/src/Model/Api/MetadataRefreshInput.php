<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/libraries/{library}/metadata/refresh: some series, some parts, or the whole library without either.
 */
readonly class MetadataRefreshInput
{
    /**
     * @param ?list<int> $series ids
     * @param ?list<int> $parts  ids
     */
    public function __construct(
        #[Assert\Count(max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public ?array $series = null,

        #[Assert\Count(max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public ?array $parts = null,

        /** Also the locked fields, which are then unlocked */
        public bool   $replaceLocked = false,
    ) {
    }
}
