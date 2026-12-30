<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /shelves/{shelf}/part, with ShelfFolderInput: which series it is, and where its files come from.
 */
readonly class ShelfSourcesInput
{
    public function __construct(
        /** Its series on RanobeDB, null to have it found: a shelf by its name, a sub-folder by the titles of its books */
        #[Assert\Positive]
        public ?int    $ranobedbId = null,

        #[Assert\Url(normalizer: 'trim')]
        #[Assert\Length(max: 2000)]
        public ?string $originalUrl = null,

        #[Assert\Length(max: 255)]
        public ?string $translationGroup = null,
    ) {
    }
}
