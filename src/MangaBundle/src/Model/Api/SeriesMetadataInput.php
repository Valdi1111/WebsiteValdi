<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\MetadataStatus;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/series/{series}/metadata.
 */
readonly class SeriesMetadataInput
{
    /**
     * @param list<string>  $authors
     * @param list<string>  $artists
     * @param list<string>  $genres
     * @param ?list<string> $locked  the fields that are locked after it; without it, the ones that were and the ones that
     *                               change
     */
    public function __construct(
        #[Assert\Length(max: 20000)]
        public ?string         $description = null,

        #[Assert\Count(max: 100)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: 255)])]
        public array           $authors = [],

        #[Assert\Count(max: 100)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: 255)])]
        public array           $artists = [],

        #[Assert\Count(max: 100)]
        #[Assert\All([new Assert\Type('string'), new Assert\Length(max: 255)])]
        public array           $genres = [],

        public ?MetadataStatus $status = null,

        #[Assert\Range(min: 1000, max: 9999)]
        public ?int            $year = null,

        #[Assert\All(new Assert\Type('string'))]
        public ?array          $locked = null,
    ) {
    }
}
