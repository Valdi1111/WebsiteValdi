<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/parts/{part}/metadata.
 */
readonly class PartMetadataInput
{
    /**
     * @param ?list<string> $locked see SeriesMetadataInput. The kind and the number are locked with the part itself
     */
    public function __construct(
        #[Assert\Length(max: 20000)]
        public ?string $description = null,

        /** "2021-11-09" */
        #[Assert\Date]
        public ?string $releaseDate = null,

        #[Assert\All(new Assert\Type('string'))]
        public ?array  $locked = null,
    ) {
    }
}
