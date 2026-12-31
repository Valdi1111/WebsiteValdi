<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * The sub-folder of a shelf that a body is about, next to the fields to change.
 */
readonly class ShelfFolderInput
{
    public function __construct(
        /** Its name, "Part 2": the first folder below the one of the shelf */
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public string $folder = '',
    ) {
    }
}
