<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * POST …/editor/rename and …/rename/preview: each file (a path of the working copy) with its new path in the book.
 */
final readonly class EditorRenameInput
{
    public function __construct(
        /** @var list<array{from: string, to: string}> */
        #[Assert\Count(min: 1, max: 10000)]
        #[Assert\All([
            new Assert\Collection(fields: [
                'from' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)],
                'to' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 1024)],
            ]),
        ])]
        public array $renames = [],
    ) {
    }
}
