<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /metadata/refresh: some books, a shelf, or the whole library without either.
 */
readonly class MetadataRefreshInput
{
    /**
     * @param ?list<int> $books ids
     */
    public function __construct(
        #[Assert\Count(max: 5000)]
        #[Assert\All(new Assert\Type('int'))]
        public ?array  $books = null,

        /** A shelf id, or `none` for the books without a shelf */
        #[Assert\NotBlank(allowNull: true)]
        #[Assert\Regex(pattern: BookListQuery::SHELF_PATTERN, message: 'The shelf must be a shelf id or "none".')]
        public ?string $shelf = null,

        /** Of the metadata of the shelves */
        public bool    $replaceLocked = false,
    ) {
    }
}
