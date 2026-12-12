<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/delete and …/delete/preview: the files (paths of the working copy).
 */
final readonly class EditorPathsInput
{
    public function __construct(
        /** @var list<string> */
        #[Assert\Count(min: 1, max: 10000)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)])]
        public array $paths = [],
    ) {
    }
}
