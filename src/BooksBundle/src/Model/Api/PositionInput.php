<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /books/{book}/position: the reading position (CFI), foliate's location counters and fraction, and the
 * anchor the reader uses to find the position again when the CFI no longer points to the same text.
 */
readonly class PositionInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string  $position = '',

        #[Assert\PositiveOrZero]
        public int     $current = 0,

        #[Assert\PositiveOrZero]
        public int     $total = 0,

        #[Assert\Range(min: 0, max: 1)]
        public float   $fraction = 0.0,

        /** Whether this read counts as the latest one (it moves the book to the top of "All books") */
        public bool    $update = true,

        /** Up to 64 characters of text from the position */
        #[Assert\Length(max: 255)]
        public ?string $text = null,

        #[Assert\Length(max: 255)]
        public ?string $prefix = null,

        #[Assert\Length(max: 255)]
        public ?string $sectionHref = null,
    ) {
    }
}
