<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}: the new name (the folder of a library never changes: the paths of its books
 * are relative to it).
 */
readonly class LibraryEditInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name = '',
    ) {
    }
}
