<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/reports/css-cleanup: the style sheets to clean of their unused rules, each with the ETag (sha1) it had
 * in the preview and the sha1 of the bytes the preview would write (cleaned_etag), so that only what was shown is
 * written (README §6.16).
 */
final readonly class EditorCssCleanupInput
{
    public function __construct(
        /** @var list<array{path: string, etag: string, cleaned_etag: string}> */
        #[Assert\Count(min: 1, max: 10000)]
        #[Assert\All([
            new Assert\Collection(fields: [
                'path' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)],
                'etag' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^[0-9a-f]{40}$/')],
                'cleaned_etag' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Regex('/^[0-9a-f]{40}$/')],
            ]),
        ])]
        public array $files = [],
    ) {
    }
}
