<?php

namespace App\BooksBundle\Model\Api;

use App\BooksBundle\Service\Editor\BookFileOperations;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/add (multipart, with the files in "files[]"): the path in the book of each file, in the order of
 * the files, and the page of the spine after which the new pages go (none: at the end).
 */
final readonly class EditorAddFilesInput
{
    public function __construct(
        /** @var list<string> */
        #[Assert\Count(min: 1, max: BookFileOperations::MAX_UPLOAD_FILES)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 1024)])]
        public array $paths = [],
        #[Assert\Length(max: 4096)]
        public ?string $after = null,
    ) {
    }
}
