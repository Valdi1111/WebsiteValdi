<?php

namespace App\Tests\BooksBundle\Model\Api;

use App\BooksBundle\Model\Api\BookmarkInput;
use App\BooksBundle\Model\Api\BookmarkUpdateInput;
use App\BooksBundle\Model\Api\NoteInput;
use App\BooksBundle\Model\Api\NoteUpdateInput;
use App\BooksBundle\Model\Api\PositionInput;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Validation of the bodies of the bookmark, note and position requests (BookmarkInput, BookmarkUpdateInput,
 * NoteInput, NoteUpdateInput, PositionInput) with the application validator, the one #[MapRequestPayload] uses:
 * - a CFI or a position is required where the annotation is created, and never empty where it can be changed;
 * - a colour is "#rrggbb";
 * - a fraction is between 0 and 1, the location counters are not negative;
 * - the short strings (label, chapter, anchor fields, position) fit their 255 character columns, the long ones
 *   (CFI, highlighted text, comment) have their own limits;
 * - complete, minimal and boundary inputs pass, and an update with nothing in it is valid.
 */
class AnnotationInputValidationTest extends KernelTestCase
{
    private const string CFI = 'epubcfi(/6/8!/4/2/1:0)';

    private function validator(): ValidatorInterface
    {
        self::bootKernel();

        return static::getContainer()->get('validator');
    }

    /**
     * @return list<string> property path of each violation, sorted
     */
    private function violations(object $input): array
    {
        $paths = array_map(
            static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            iterator_to_array($this->validator()->validate($input), false),
        );
        sort($paths);

        return $paths;
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function validInputs(): iterable
    {
        $short = str_repeat('a', 255);
        $cfi = 'epubcfi(' . str_repeat('/', 4087) . ')';
        $long = str_repeat('a', 20000);

        yield 'bookmark: cfi alone' => [new BookmarkInput(cfi: self::CFI)];
        yield 'bookmark: complete' => [new BookmarkInput(self::CFI, 'The duel', 'Chapter 3', 0.25, 'after', 'before', 'further', 'OEBPS/Text/chapter3.xhtml')];
        yield 'bookmark: start of the book' => [new BookmarkInput(cfi: self::CFI, fraction: 0.0)];
        yield 'bookmark: end of the book' => [new BookmarkInput(cfi: self::CFI, fraction: 1.0)];
        yield 'bookmark: longest values' => [new BookmarkInput($cfi, $short, $short, 1.0, $short, $short, $short, $short)];
        yield 'bookmark: multi-byte text counts characters' => [new BookmarkInput(cfi: self::CFI, text: str_repeat('日', 255))];

        yield 'bookmark update: nothing' => [new BookmarkUpdateInput()];
        yield 'bookmark update: moved' => [new BookmarkUpdateInput(cfi: self::CFI, sectionHref: 'OEBPS/Text/chapter5.xhtml')];
        yield 'bookmark update: complete' => [new BookmarkUpdateInput(self::CFI, 0.5, 'after', 'before', 'further', 'OEBPS/Text/chapter5.xhtml')];
        yield 'bookmark update: boundaries' => [new BookmarkUpdateInput($cfi, 1.0, $short, $short, $short, $short)];
        yield 'bookmark update: start of the book' => [new BookmarkUpdateInput(fraction: 0.0)];
        yield 'bookmark update: label' => [new BookmarkUpdateInput(label: $short)];
        yield 'bookmark update: label cleared' => [new BookmarkUpdateInput(label: '')];

        yield 'note: cfi alone' => [new NoteInput(cfi: self::CFI)];
        yield 'note: complete' => [new NoteInput(self::CFI, 'highlighted', 'A comment', '#4caf50', 'Chapter 3', 'before', 'after', 'OEBPS/Text/chapter3.xhtml')];
        yield 'note: upper-case colour' => [new NoteInput(cfi: self::CFI, color: '#4CAF50')];
        yield 'note: longest values' => [new NoteInput($cfi, $long, $long, '#000000', $short, $short, $short, $short)];

        yield 'note update: nothing' => [new NoteUpdateInput()];
        yield 'note update: colour' => [new NoteUpdateInput(color: '#2196f3')];
        yield 'note update: comment' => [new NoteUpdateInput(note: 'A comment')];
        yield 'note update: comment cleared' => [new NoteUpdateInput(note: '')];
        yield 'note update: moved' => [new NoteUpdateInput(cfi: self::CFI, prefix: 'before', suffix: 'after', sectionHref: 'OEBPS/Text/chapter5.xhtml')];
        yield 'note update: longest values' => [new NoteUpdateInput($long, '#FFFFFF', $cfi, $short, $short, $short)];

        yield 'position: position alone' => [new PositionInput(position: self::CFI)];
        yield 'position: complete' => [new PositionInput(self::CFI, 10, 200, 0.05, false, 'after', 'before', 'OEBPS/Text/chapter3.xhtml')];
        yield 'position: end of the book' => [new PositionInput(self::CFI, 200, 200, 1.0)];
        yield 'position: longest values' => [new PositionInput($short, 0, 0, 0.0, true, $short, $short, $short)];
    }

    #[DataProvider('validInputs')]
    public function testAValidInputHasNoViolations(object $input): void
    {
        $this->assertSame([], $this->violations($input));
    }

    /**
     * @return iterable<string, array{object, list<string>}>
     */
    public static function invalidInputs(): iterable
    {
        $short = str_repeat('a', 256);
        $cfi = str_repeat('/', 4097);
        $long = str_repeat('a', 20001);

        // Blank CFI / position
        yield 'bookmark: no cfi' => [new BookmarkInput(), ['cfi']];
        yield 'bookmark: empty cfi' => [new BookmarkInput(cfi: ''), ['cfi']];
        yield 'note: no cfi' => [new NoteInput(), ['cfi']];
        yield 'note: empty cfi' => [new NoteInput(cfi: ''), ['cfi']];
        yield 'position: no position' => [new PositionInput(), ['position']];
        yield 'position: empty position' => [new PositionInput(position: ''), ['position']];
        yield 'bookmark update: empty cfi' => [new BookmarkUpdateInput(cfi: ''), ['cfi']];
        yield 'note update: empty cfi' => [new NoteUpdateInput(cfi: ''), ['cfi']];

        // Colour
        yield 'note: colour name' => [new NoteInput(cfi: self::CFI, color: 'yellow'), ['color']];
        yield 'note: short hex colour' => [new NoteInput(cfi: self::CFI, color: '#fff'), ['color']];
        yield 'note: colour without hash' => [new NoteInput(cfi: self::CFI, color: 'ffeb3b'), ['color']];
        yield 'note: colour with alpha' => [new NoteInput(cfi: self::CFI, color: '#ffeb3b80'), ['color']];
        yield 'note: colour with a non-hex digit' => [new NoteInput(cfi: self::CFI, color: '#ffeb3g'), ['color']];
        yield 'note: css in the colour' => [new NoteInput(cfi: self::CFI, color: '#ffeb3b;background:url(x)'), ['color']];
        yield 'note update: colour name' => [new NoteUpdateInput(color: 'yellow'), ['color']];
        yield 'note update: short hex colour' => [new NoteUpdateInput(color: '#fff'), ['color']];

        // Fraction and counters
        yield 'bookmark: negative fraction' => [new BookmarkInput(cfi: self::CFI, fraction: -0.01), ['fraction']];
        yield 'bookmark: fraction over 1' => [new BookmarkInput(cfi: self::CFI, fraction: 1.01), ['fraction']];
        yield 'bookmark update: negative fraction' => [new BookmarkUpdateInput(fraction: -0.01), ['fraction']];
        yield 'bookmark update: fraction over 1' => [new BookmarkUpdateInput(fraction: 1.01), ['fraction']];
        yield 'position: negative fraction' => [new PositionInput(position: self::CFI, fraction: -0.01), ['fraction']];
        yield 'position: fraction over 1' => [new PositionInput(position: self::CFI, fraction: 1.01), ['fraction']];
        yield 'position: negative current' => [new PositionInput(position: self::CFI, current: -1), ['current']];
        yield 'position: negative total' => [new PositionInput(position: self::CFI, total: -1), ['total']];

        // Lengths
        yield 'bookmark: long cfi' => [new BookmarkInput(cfi: $cfi), ['cfi']];
        yield 'bookmark: long label' => [new BookmarkInput(cfi: self::CFI, label: $short), ['label']];
        yield 'bookmark: long chapter' => [new BookmarkInput(cfi: self::CFI, chapter: $short), ['chapter']];
        yield 'bookmark: long text' => [new BookmarkInput(cfi: self::CFI, text: $short), ['text']];
        yield 'bookmark: long prefix' => [new BookmarkInput(cfi: self::CFI, prefix: $short), ['prefix']];
        yield 'bookmark: long suffix' => [new BookmarkInput(cfi: self::CFI, suffix: $short), ['suffix']];
        yield 'bookmark: long section href' => [new BookmarkInput(cfi: self::CFI, sectionHref: $short), ['sectionHref']];

        yield 'bookmark update: long label' => [new BookmarkUpdateInput(label: $short), ['label']];
        yield 'bookmark update: long cfi' => [new BookmarkUpdateInput(cfi: $cfi), ['cfi']];
        yield 'bookmark update: long text' => [new BookmarkUpdateInput(text: $short), ['text']];
        yield 'bookmark update: long prefix' => [new BookmarkUpdateInput(prefix: $short), ['prefix']];
        yield 'bookmark update: long suffix' => [new BookmarkUpdateInput(suffix: $short), ['suffix']];
        yield 'bookmark update: long section href' => [new BookmarkUpdateInput(sectionHref: $short), ['sectionHref']];

        yield 'note: long cfi' => [new NoteInput(cfi: $cfi), ['cfi']];
        yield 'note: long text' => [new NoteInput(cfi: self::CFI, text: $long), ['text']];
        yield 'note: long comment' => [new NoteInput(cfi: self::CFI, note: $long), ['note']];
        yield 'note: long chapter' => [new NoteInput(cfi: self::CFI, chapter: $short), ['chapter']];
        yield 'note: long prefix' => [new NoteInput(cfi: self::CFI, prefix: $short), ['prefix']];
        yield 'note: long suffix' => [new NoteInput(cfi: self::CFI, suffix: $short), ['suffix']];
        yield 'note: long section href' => [new NoteInput(cfi: self::CFI, sectionHref: $short), ['sectionHref']];

        yield 'note update: long comment' => [new NoteUpdateInput(note: $long), ['note']];
        yield 'note update: long cfi' => [new NoteUpdateInput(cfi: $cfi), ['cfi']];
        yield 'note update: long prefix' => [new NoteUpdateInput(prefix: $short), ['prefix']];
        yield 'note update: long suffix' => [new NoteUpdateInput(suffix: $short), ['suffix']];
        yield 'note update: long section href' => [new NoteUpdateInput(sectionHref: $short), ['sectionHref']];

        yield 'position: long position' => [new PositionInput(position: $short), ['position']];
        yield 'position: long text' => [new PositionInput(position: self::CFI, text: $short), ['text']];
        yield 'position: long prefix' => [new PositionInput(position: self::CFI, prefix: $short), ['prefix']];
        yield 'position: long section href' => [new PositionInput(position: self::CFI, sectionHref: $short), ['sectionHref']];

        // Every wrong field is reported, not only the first one
        yield 'bookmark: several fields' => [new BookmarkInput('', $short, null, 2.0, null, $short), ['cfi', 'fraction', 'label', 'prefix']];
        yield 'note: several fields' => [new NoteInput('', null, null, 'red', null, null, $short, $short), ['cfi', 'color', 'sectionHref', 'suffix']];
        yield 'position: several fields' => [new PositionInput('', -1, -1, 2.0), ['current', 'fraction', 'position', 'total']];
    }

    /**
     * @param list<string> $paths property path of each expected violation, sorted
     */
    #[DataProvider('invalidInputs')]
    public function testAnInvalidInputIsReportedOnItsField(object $input, array $paths): void
    {
        $this->assertSame($paths, $this->violations($input));
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function coloursThatOnlyLookValid(): iterable
    {
        yield 'note: empty colour' => [new NoteInput(cfi: self::CFI, color: '')];
        yield 'note: colour followed by a line break' => [new NoteInput(cfi: self::CFI, color: "#ffeb3b\n")];
        yield 'note update: empty colour' => [new NoteUpdateInput(color: '')];
        yield 'note update: colour followed by a line break' => [new NoteUpdateInput(color: "#ffeb3b\n")];
    }

    /**
     * The colour is stored as it is and written into the highlight's style by the reader: only "#rrggbb" may pass.
     * Regex alone lets two values through: it skips an empty string, and "$" also matches before a final line break.
     */
    #[DataProvider('coloursThatOnlyLookValid')]
    public function testAColourThatIsNotExactlyAHexColourIsRefused(object $input): void
    {
        $this->assertSame(['color'], $this->violations($input));
    }
}
