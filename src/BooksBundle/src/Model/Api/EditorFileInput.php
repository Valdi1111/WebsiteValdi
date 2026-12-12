<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * PUT …/editor/files/{path}: the new content of a text file of the working copy (the ETag it was loaded with is
 * the If-Match header).
 */
final readonly class EditorFileInput
{
    public function __construct(
        #[Assert\NotNull]
        public ?string $content = null,
    ) {
    }
}
