<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/split/preview: the page to split (a path of the working copy) and the cursor, as the editor shows it:
 * the line and the column from 1, the column in UTF-16 units of the line (as CodeMirror counts).
 */
final readonly class EditorSplitPreviewInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 4096)]
        public string $path = '',

        #[Assert\Positive]
        public int    $line = 1,

        #[Assert\Positive]
        public int    $column = 1,
    ) {
    }
}
