<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /shelves/preview: a folder of the library ("/Overlord"), with the constraints of ShelfInput.
 */
readonly class ShelfPreviewQuery
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $path = '',
    ) {
    }
}
