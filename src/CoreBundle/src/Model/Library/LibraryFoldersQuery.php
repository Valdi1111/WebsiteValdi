<?php

namespace App\CoreBundle\Model\Library;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/libraries/folders: a folder of the server ("/media/disk"), with the constraints of
 * LibraryInput.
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
