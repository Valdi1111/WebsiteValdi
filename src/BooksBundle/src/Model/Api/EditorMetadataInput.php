<?php

namespace App\BooksBundle\Model\Api;

use App\BooksBundle\Model\Epub\EpubXmlNodes;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * PUT …/editor/metadata: the metadata of the package document as the metadata editor sends them back (README §6.12).
 *
 * The entries of the lists carry the "index" GET gave them: the position of their element among the elements of the
 * same name in the package document as it was read. An entry with an index changes that element (and keeps its other
 * attributes and refinements); an entry without one is a new element; an element whose index is not sent back is
 * removed. "etag" is the sha1 of the package document as it was read: the indexes only mean something for that file.
 *
 * Inside the lists the keys are snake_case as they are sent: the name converter renames the properties of this class
 * only. A person is {index, name, role, file_as} (role: a MARC relator code, "aut", "ill"...), a language or a subject
 * {index, value}, an identifier {index, value, scheme}.
 *
 * Only the shape and the lengths are checked here. The formats (a W3CDTF date, a language tag, a relator code, a
 * number for the volume) are checked by EpubMetadataEditor when a value changes: a book often carries values that do
 * not follow them ("en_US", a date with a space), and sending them back unchanged must not refuse the other changes.
 */
final readonly class EditorMetadataInput
{
    /**
     * The values are trimmed as the editor trims them before NotBlank looks at them: " " or "\u{3000}" alone would
     * write an empty element (an empty unique dc:identifier, a dc:creator without a name)
     */
    private const array TRIM = [EpubXmlNodes::class, 'trim'];

    public function __construct(
        #[Assert\NotBlank]
        public ?string $etag = null,

        #[Assert\NotBlank(message: 'The book needs a title.')]
        #[Assert\Length(max: 1000)]
        public ?string $title = null,

        /** @var list<array{index?: ?int, name: string, role?: ?string, file_as?: ?string}> */
        #[Assert\Count(max: 200)]
        #[Assert\All([new Assert\Collection(fields: [
            'index' => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'name' => [new Assert\NotBlank(normalizer: self::TRIM), new Assert\Type('string'), new Assert\Length(max: 1000)],
            'role' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 100)]),
            'file_as' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 1000)]),
        ])])]
        public array   $creators = [],

        /** @var list<array{index?: ?int, name: string, role?: ?string, file_as?: ?string}> */
        #[Assert\Count(max: 200)]
        #[Assert\All([new Assert\Collection(fields: [
            'index' => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'name' => [new Assert\NotBlank(normalizer: self::TRIM), new Assert\Type('string'), new Assert\Length(max: 1000)],
            'role' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 100)]),
            'file_as' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 1000)]),
        ])])]
        public array   $contributors = [],

        /** @var list<array{index?: ?int, value: string}> */
        #[Assert\Count(min: 1, max: 50, minMessage: 'The book needs at least one language.')]
        #[Assert\All([new Assert\Collection(fields: [
            'index' => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'value' => [new Assert\NotBlank(normalizer: self::TRIM), new Assert\Type('string'), new Assert\Length(max: 100)],
        ])])]
        public array   $languages = [],

        #[Assert\Length(max: 1000)]
        public ?string $publisher = null,

        #[Assert\Length(max: 100)]
        public ?string $date = null,

        #[Assert\Length(max: 65535)]
        public ?string $description = null,

        /** @var list<array{index?: ?int, value: string}> */
        #[Assert\Count(max: 500)]
        #[Assert\All([new Assert\Collection(fields: [
            'index' => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'value' => [new Assert\NotBlank(normalizer: self::TRIM), new Assert\Type('string'), new Assert\Length(max: 1000)],
        ])])]
        public array   $subjects = [],

        /** @var list<array{index?: ?int, value: string, scheme?: ?string}> */
        #[Assert\Count(min: 1, max: 50, minMessage: 'The book needs an identifier.')]
        #[Assert\All([new Assert\Collection(fields: [
            'index' => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'value' => [new Assert\NotBlank(normalizer: self::TRIM), new Assert\Type('string'), new Assert\Length(max: 1000)],
            'scheme' => new Assert\Optional([new Assert\Type('string'), new Assert\Length(max: 100)]),
        ])])]
        public array   $identifiers = [],

        #[Assert\Length(max: 65535)]
        public ?string $rights = null,

        #[Assert\Length(max: 1000)]
        public ?string $series = null,

        /** The volume in the series ("2", "2.5") */
        #[Assert\Length(max: 100)]
        public ?string $seriesIndex = null,
    ) {
    }
}
