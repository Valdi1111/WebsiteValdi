<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/merge/preview: the pages to merge (paths of the working copy), at least two, in any order: they are
 * merged in spine order.
 */
final readonly class EditorMergePreviewInput
{
    public function __construct(
        /** @var list<string> */
        #[Assert\Count(min: 2, max: 10000, minMessage: 'Choose at least two pages to merge.')]
        #[Assert\All([new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)])]
        public array $paths = [],
    ) {
    }
}
