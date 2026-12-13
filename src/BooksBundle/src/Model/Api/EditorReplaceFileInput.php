<?php

namespace App\BooksBundle\Model\Api;

use App\BooksBundle\Service\Editor\BookFindReplace;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One file of a Replace (EditorReplaceInput): its path and ETag as the search answered them, and the matches of the
 * file to leave as they are (their index in the file, from 0, as the search numbered them).
 */
final readonly class EditorReplaceFileInput
{
    /**
     * @param list<int> $skip
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 4096)]
        public string $path = '',

        /** The sha1 of the file when it was searched (Regex lets an empty string through, NotBlank does not) */
        #[Assert\NotBlank(message: 'The ETag of the search is missing.')]
        #[Assert\Regex(pattern: '/^[0-9a-f]{40}\z/', message: 'The ETag of the search is not a sha1.')]
        public string $etag = '',

        /** Only rows the search showed can be unticked: at most as many as it shows */
        #[Assert\Count(max: BookFindReplace::MAX_ROWS)]
        #[Assert\All([new Assert\PositiveOrZero()])]
        public array  $skip = [],
    ) {
    }
}
