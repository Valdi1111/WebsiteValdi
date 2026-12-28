<?php

namespace App\MangaBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/libraries/{library}/restore.
 */
readonly class PathsInput
{
    /**
     * @param list<string> $paths from the folder of the library, as the lists of what is ignored have them
     */
    public function __construct(
        #[Assert\Count(min: 1, max: 5000)]
        #[Assert\All([new Assert\Type('string'), new Assert\NotBlank(), new Assert\Length(max: 1000)])]
        public array $paths = [],
    ) {
    }
}
