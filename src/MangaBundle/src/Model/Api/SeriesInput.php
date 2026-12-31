<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}/series/{series}.
 */
readonly class SeriesInput
{
    public function __construct(
        public ReadingMode      $readingMode,
        public ReadingDirection $readingDirection,

        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string           $title = '',

        /** Null: as the library */
        public ?PlainNumber     $plainNumber = null,

        #[Assert\Url(normalizer: 'trim')]
        #[Assert\Length(max: 2000)]
        public ?string          $originalUrl = null,

        #[Assert\Length(max: 255)]
        public ?string          $translationGroup = null,
    ) {
    }
}
