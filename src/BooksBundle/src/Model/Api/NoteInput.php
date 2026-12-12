<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /books/{book}/notes: the highlighted range (CFI), its text, the user's comment and colour, and the
 * context the reader uses to find the text again when the CFI no longer points to it (see TextAnchorTrait).
 */
readonly class NoteInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 4096)]
        public string  $cfi = '',

        /** The highlighted text: the exact text of the anchor */
        #[Assert\Length(max: 20000)]
        public ?string $text = null,

        #[Assert\Length(max: 20000)]
        public ?string $note = null,

        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}\z/', message: 'The color must be a hex color like #ffeb3b.')]
        public string  $color = '#ffeb3b',

        #[Assert\Length(max: 255)]
        public ?string $chapter = null,

        #[Assert\Length(max: 255)]
        public ?string $prefix = null,

        #[Assert\Length(max: 255)]
        public ?string $suffix = null,

        #[Assert\Length(max: 255)]
        public ?string $sectionHref = null,
    ) {
    }
}
