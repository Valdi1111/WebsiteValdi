<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * PUT …/editor/cover: the image (a path of the working copy) that becomes the cover.
 */
final readonly class EditorCoverInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 4096)]
        public string $path = '',
    ) {
    }
}
