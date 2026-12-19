<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/merge: the pages to merge, each with the ETag (sha1) the preview answered for it, so that only what
 * was previewed is merged.
 */
final readonly class EditorMergeInput
{
    public function __construct(
        /** @var list<array{path: string, etag: string}> */
        #[Assert\Count(min: 2, max: 10000, minMessage: 'Choose at least two pages to merge.')]
        #[Assert\All([
            new Assert\Collection(fields: [
                'path' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)],
                'etag' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^[0-9a-f]{40}\z/')],
            ]),
        ])]
        public array $files = [],
    ) {
    }
}
