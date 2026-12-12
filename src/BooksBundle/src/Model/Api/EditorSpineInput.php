<?php

namespace App\BooksBundle\Model\Api;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * PUT …/editor/spine: the whole spine in its new order, each page (a path of the working copy) linear or not. A
 * page left out leaves the spine; a book needs at least one.
 */
final readonly class EditorSpineInput
{
    public function __construct(
        /** @var list<array{path: string, linear: bool}> */
        #[Assert\Count(min: 1, max: 10000)]
        #[Assert\All([
            new Assert\Collection(fields: [
                'path' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 4096)],
                'linear' => [new Assert\NotNull(), new Assert\Type('bool')],
            ]),
        ])]
        public array $spine = [],
    ) {
    }
}
