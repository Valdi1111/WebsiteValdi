<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /shelves/{shelf}: the new name, and its series on RanobeDB, where the new volumes are looked for; null
 * to find it by name (the folder of a shelf never changes).
 */
readonly class ShelfEditInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name = '',
        #[Assert\Positive]
        public ?int   $ranobedbId = null,
    ) {
    }
}
