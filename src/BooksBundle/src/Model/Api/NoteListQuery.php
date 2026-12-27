<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /notes and GET /notes/export: the notes of the current user in the library, searched and filtered
 * on the server. The export ignores the page.
 */
readonly class NoteListQuery
{
    public function __construct(
        #[Assert\Range(min: 1, max: 100)]
        public int     $limit = 50,

        #[Assert\PositiveOrZero]
        public int     $offset = 0,

        /** Words searched in the highlighted text and in the comment; every word must match one of them */
        #[Assert\Length(max: 255)]
        public ?string $q = null,

        #[Assert\Regex(pattern: '/^#[0-9a-fA-F]{6}\z/', message: 'The color must be a hex color like #ffeb3b.')]
        public ?string $color = null,
    ) {
    }

    /**
     * The words of the search, at most 8 (the rest is ignored)
     *
     * @return list<string>
     */
    public function terms(): array
    {
        $words = preg_split('/\s+/u', trim($this->q ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_slice($words, 0, 8);
    }

    public function isFiltered(): bool
    {
        return $this->terms() !== [] || $this->color !== null;
    }
}
