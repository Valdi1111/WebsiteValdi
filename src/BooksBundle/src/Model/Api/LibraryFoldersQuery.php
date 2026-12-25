<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /libraries/folders: a folder of the server ("/media/disk"), with the constraints of LibraryInput.
 */
readonly class LibraryFoldersQuery
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $folder = '',
    ) {
    }
}
