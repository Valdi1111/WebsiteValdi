<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/replace: the search of the dry run again, and the files it found with their ETag and the matches
 * the user unticked. The server finds the matches again and replaces them in every file, or in none when one of
 * the files changed since (README §6.11).
 */
final readonly class EditorReplaceInput
{
    /**
     * @param list<EditorReplaceFileInput> $files
     */
    public function __construct(
        #[Assert\NotNull(message: 'The search is missing.')]
        #[Assert\Valid]
        public ?EditorSearchInput $search = null,

        #[Assert\Count(min: 1, max: 10000, minMessage: 'No file to replace in.')]
        #[Assert\Valid]
        public array              $files = [],
    ) {
    }
}
