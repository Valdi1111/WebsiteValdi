<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/add/xhtml: the path of the new page in the book, and the page of the spine after which it goes
 * (none: at the end).
 */
final readonly class EditorNewXhtmlInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 1024)]
        public string $path = '',
        #[Assert\Length(max: 4096)]
        public ?string $after = null,
    ) {
    }
}
