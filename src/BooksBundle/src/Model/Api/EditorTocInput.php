<?php

namespace App\BooksBundle\Model\Api;

use App\BooksBundle\Service\Editor\EpubTocEditor;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * PUT …/editor/toc: the table of contents to write into the nav and the NCX (README §6.12), as a flat list in reading
 * order. Each entry: title; path, the entry name of the target file; fragment, the id in it (none for the top of the
 * file); depth, 1 for the top level and at most one more than the entry before it. An entry made from a heading of
 * the proposal (POST …/toc/generate) also carries heading_index, the position of that heading in its page, and
 * heading_text, its text then: the heading gets the fragment as its id when it has none.
 *
 * etag is the one GET …/toc answered: the nav or the NCX changed since is a conflict. The keys inside the list are
 * snake_case as they are sent (the name converter renames the properties of this class only); the depths and the
 * targets are checked by EpubTocEditor.
 */
final readonly class EditorTocInput
{
    public function __construct(
        #[Assert\NotBlank]
        public ?string $etag = null,

        /** @var list<array{title: string, path: string, fragment?: ?string, depth: int, heading_index?: ?int, heading_text?: ?string}> */
        #[Assert\Count(min: 1, max: 10000, minMessage: 'The table of contents needs at least one entry.')]
        #[Assert\All([new Assert\Collection(fields: [
            'title' => [new Assert\NotBlank(message: 'Every entry needs a title.'), new Assert\Type('string'), new Assert\Length(max: 1000)],
            'path' => [new Assert\NotBlank(message: 'Every entry needs a target file.'), new Assert\Type('string'), new Assert\Length(max: 1024)],
            'fragment' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 1000)]),
            'depth' => [new Assert\NotNull(), new Assert\Type('integer'), new Assert\Range(min: 1, max: EpubTocEditor::MAX_DEPTH)],
            'heading_index' => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'heading_text' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 10000)]),
        ])])]
        public array   $entries = [],
    ) {
    }
}
