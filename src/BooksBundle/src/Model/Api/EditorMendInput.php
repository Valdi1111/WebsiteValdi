<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/mend: the files to mend, each with the ETag (sha1) it had in the preview, so that only what was
 * shown is written.
 */
final readonly class EditorMendInput
{
    public function __construct(
        /** @var list<array{path: string, etag: string}> */
        #[Assert\Count(min: 1, max: 10000)]
        #[Assert\All([
            new Assert\Collection(fields: [
                'path' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)],
                'etag' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^[0-9a-f]{40}$/')],
            ]),
        ])]
        public array $files = [],
    ) {
    }
}
