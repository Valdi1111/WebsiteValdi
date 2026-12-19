<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/split: the page to split, the ETag (sha1) the preview answered for it, so that only the page that was
 * previewed is cut, and the cursor (line and column from 1, the column in UTF-16 units of the line).
 */
final readonly class EditorSplitInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 4096)]
        public string $path = '',

        /** The sha1 of the page in the preview (Regex lets an empty string through, NotBlank does not) */
        #[Assert\NotBlank(message: 'The ETag of the preview is missing.')]
        #[Assert\Regex(pattern: '/^[0-9a-f]{40}\z/', message: 'The ETag of the preview is not a sha1.')]
        public string $etag = '',

        #[Assert\Positive]
        public int    $line = 1,

        #[Assert\Positive]
        public int    $column = 1,
    ) {
    }
}
