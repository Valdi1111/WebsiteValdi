<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /books/{book}/bookmarks/{bookmark}: the user changes the label, or the reader moves a bookmark whose text
 * it found elsewhere (new CFI and section) or completes the anchor of a bookmark saved without one. Fields left out
 * (null) are not changed; an empty "label" clears it.
 */
readonly class BookmarkUpdateInput
{
    public function __construct(
        #[Assert\Length(min: 1, max: 4096)]
        public ?string $cfi = null,

        #[Assert\Range(min: 0, max: 1)]
        public ?float  $fraction = null,

        #[Assert\Length(max: 255)]
        public ?string $text = null,

        #[Assert\Length(max: 255)]
        public ?string $prefix = null,

        #[Assert\Length(max: 255)]
        public ?string $suffix = null,

        #[Assert\Length(max: 255)]
        public ?string $sectionHref = null,

        #[Assert\Length(max: 255)]
        public ?string $label = null,
    ) {
    }
}
