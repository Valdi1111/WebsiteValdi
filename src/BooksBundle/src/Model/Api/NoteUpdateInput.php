<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /books/{book}/notes/{note}: the user changes the comment or the colour, or the reader moves a note whose
 * text it found elsewhere (new CFI and section) or completes its anchor. Fields left out (null) are not changed; an
 * empty "note" clears the comment.
 */
readonly class NoteUpdateInput
{
    public function __construct(
        #[Assert\Length(max: 20000)]
        public ?string $note = null,

        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}\z/', message: 'The color must be a hex color like #ffeb3b.')]
        public ?string $color = null,

        #[Assert\Length(min: 1, max: 4096)]
        public ?string $cfi = null,

        #[Assert\Length(max: 255)]
        public ?string $prefix = null,

        #[Assert\Length(max: 255)]
        public ?string $suffix = null,

        #[Assert\Length(max: 255)]
        public ?string $sectionHref = null,
    ) {
    }
}
