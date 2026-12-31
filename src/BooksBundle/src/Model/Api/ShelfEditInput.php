<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /shelves/{shelf} (the folder of a shelf never changes).
 */
readonly class ShelfEditInput extends ShelfSourcesInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name = '',

        ?int          $ranobedbId = null,

        /** An admin chose the series that the shelf has already, which was found by name. Another number is always a choice */
        public bool   $ranobedbManual = false,

        ?string       $originalUrl = null,

        ?string       $translationGroup = null,
    ) {
        parent::__construct($ranobedbId, $originalUrl, $translationGroup);
    }
}
