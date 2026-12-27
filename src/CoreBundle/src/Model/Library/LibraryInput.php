<?php

namespace App\CoreBundle\Model\Library;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/libraries: the name and the absolute folder of the new library (AbstractLibraryManager checks the
 * folder).
 */
readonly class LibraryInput
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $name = '',
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public string $folder = '',
    ) {
    }
}
