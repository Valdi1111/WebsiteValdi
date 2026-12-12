<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/mend/preview: the files to preview Mend for (paths of the working copy); none given (null) means
 * every XHTML file that is not well-formed.
 */
final readonly class EditorMendPreviewInput
{
    public function __construct(
        /** @var list<string>|null */
        #[Assert\Count(min: 1, max: 10000)]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)])]
        public ?array $paths = null,
    ) {
    }
}
