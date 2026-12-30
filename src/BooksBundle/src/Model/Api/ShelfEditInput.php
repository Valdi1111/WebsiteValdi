<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /shelves/{shelf} (the folder of a shelf never changes).
 */
readonly class ShelfEditInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string  $name = '',

        /** Its series on RanobeDB, where the new volumes are looked for; null to find it by name */
        #[Assert\Positive]
        public ?int    $ranobedbId = null,

        /** An admin chose the series that the shelf has already, which was found by name. Another number is always a choice */
        public bool    $ranobedbManual = false,

        #[Assert\Url(normalizer: 'trim')]
        #[Assert\Length(max: 2000)]
        public ?string $originalUrl = null,

        #[Assert\Length(max: 255)]
        public ?string $translationGroup = null,
    ) {
    }
}
