<?php

namespace App\BooksBundle\Model\Api;

use App\BooksBundle\Model\BookListSort;
use App\BooksBundle\Model\BookReadStatus;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /books/all: one page of the library, searched, filtered and sorted on the server.
 */
readonly class BookListQuery
{
    /** Value of `shelf` for the books that are in no shelf */
    public const string SHELF_NONE = 'none';
    public const string SHELF_PATTERN = '/^(none|[1-9]\d{0,9})\z/';

    public function __construct(
        #[Assert\Range(min: 1, max: 100)]
        public int             $limit = 20,

        #[Assert\PositiveOrZero]
        public int             $offset = 0,

        /** Words searched in the title, the authors, the series and the path; every word must match one of them */
        #[Assert\Length(max: 255)]
        public ?string         $q = null,

        public BookListSort    $sort = BookListSort::Recent,

        /** `asc` or `desc`; the natural direction of the sort when missing */
        #[Assert\Choice(choices: ['asc', 'desc'])]
        public ?string         $order = null,

        public ?BookReadStatus $status = null,

        /** A shelf id, or `none` for the books without a shelf */
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: self::SHELF_PATTERN, message: 'The shelf must be a shelf id or "none".')]
        public ?string         $shelf = null,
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

    public function direction(): \SortDirection
    {
        return match ($this->order) {
            'asc' => \SortDirection::Ascending,
            'desc' => \SortDirection::Descending,
            default => $this->sort->defaultDirection(),
        };
    }

    /**
     * Whether any filter or search narrows the list (the sort does not)
     */
    public function isFiltered(): bool
    {
        return $this->terms() !== [] || $this->status !== null || $this->shelf !== null;
    }
}
