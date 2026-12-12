<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /books/{book}/bookmarks: where the bookmark is (CFI) and the anchor the reader uses to find it again
 * when the CFI no longer points to the same text (see TextAnchorTrait).
 */
readonly class BookmarkInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 4096)]
        public string  $cfi = '',

        #[Assert\Length(max: 255)]
        public ?string $label = null,

        #[Assert\Length(max: 255)]
        public ?string $chapter = null,

        #[Assert\Range(min: 0, max: 1)]
        public float   $fraction = 0.0,

        /** Up to 64 characters of text from the bookmarked point */
        #[Assert\Length(max: 255)]
        public ?string $text = null,

        #[Assert\Length(max: 255)]
        public ?string $prefix = null,

        #[Assert\Length(max: 255)]
        public ?string $suffix = null,

        #[Assert\Length(max: 255)]
        public ?string $sectionHref = null,
    ) {
    }
}
