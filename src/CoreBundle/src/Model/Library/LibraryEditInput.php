<?php

namespace App\CoreBundle\Model\Library;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PUT /api/libraries/{library}: the new name (the folder of a library never changes: the paths of what it
 * holds are relative to it).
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
