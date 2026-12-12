<?php

namespace App\Tests\BooksBundle\Entity;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Model\Api\BookmarkInput;
use App\BooksBundle\Model\Api\BookmarkUpdateInput;
use App\BooksBundle\Model\Api\NoteInput;
use App\BooksBundle\Model\Api\NoteUpdateInput;
use App\BooksBundle\Model\Api\PositionInput;
use App\CoreBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The text anchor (TextAnchorTrait: prefix, suffix, section href) of notes, bookmarks and of the reading position,
 * and how it travels through the application serializer (snake_case names):
 * - BookProgress::setAnchor() sets the text, prefix and section at once, clears the suffix, and clears everything
 *   without arguments;
 * - a note in "book:note" carries prefix, suffix and section_href, and no longer section_index;
 * - a bookmark in "book:bookmark" carries text, prefix, suffix and section_href;
 * - neither exposes its book or user;
 * - a progress serialized as "GET /books/{book}" does (no groups) carries the anchor of the position;
 * - the snake_case body of a request fills the camelCase properties of the input DTOs.
 */
class TextAnchorTest extends KernelTestCase
{
    private function serializer(): SerializerInterface
    {
        self::bootKernel();

        return static::getContainer()->get('serializer');
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(object $entity, ?string $group): array
    {
        $json = $this->serializer()->serialize($entity, 'json', $group === null ? [] : ['groups' => [$group]]);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function book(): Book
    {
        $book = (new Book())->setUrl('/Saga/Vol 2.epub');
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);

        return $book;
    }

    private function user(): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 11);

        return $user;
    }

    public function testTheAnchorIsEmptyByDefault(): void
    {
        foreach ([new BookNote(), new BookBookmark(), new BookProgress()] as $entity) {
            $this->assertNull($entity->getPrefix(), $entity::class);
            $this->assertNull($entity->getSuffix(), $entity::class);
            $this->assertNull($entity->getSectionHref(), $entity::class);
        }
        $this->assertNull((new BookBookmark())->getText());
        $this->assertNull((new BookProgress())->getText());
    }

    public function testTheAnchorSettersAreFluentAndNullable(): void
    {
        foreach ([new BookNote(), new BookBookmark(), new BookProgress()] as $entity) {
            $this->assertSame($entity, $entity->setPrefix('before')->setSuffix('after')->setSectionHref('OEBPS/x.xhtml'));
            $this->assertSame(['before', 'after', 'OEBPS/x.xhtml'], [$entity->getPrefix(), $entity->getSuffix(), $entity->getSectionHref()]);

            $entity->setPrefix(null)->setSuffix(null)->setSectionHref(null);
            $this->assertSame([null, null, null], [$entity->getPrefix(), $entity->getSuffix(), $entity->getSectionHref()]);
        }
    }

    public function testSetAnchorOfAProgressSetsTheWholeAnchorAndClearsTheSuffix(): void
    {
        $progress = (new BookProgress())->setPosition('epubcfi(/6/8!/4/2/1:0)')->setSuffix('a suffix a position never has');

        $this->assertSame($progress, $progress->setAnchor('text after the position', 'text before it', 'OEBPS/Text/chapter3.xhtml'));

        $this->assertSame('text after the position', $progress->getText());
        $this->assertSame('text before it', $progress->getPrefix());
        $this->assertNull($progress->getSuffix());
        $this->assertSame('OEBPS/Text/chapter3.xhtml', $progress->getSectionHref());
        $this->assertSame('epubcfi(/6/8!/4/2/1:0)', $progress->getPosition(), 'The position itself is not part of the anchor');
    }

    public function testSetAnchorWithoutArgumentsClearsTheAnchor(): void
    {
        $progress = (new BookProgress())
            ->setText('text after the position')
            ->setPrefix('text before it')
            ->setSuffix('text after it')
            ->setSectionHref('OEBPS/Text/chapter3.xhtml');

        $progress->setAnchor();

        $this->assertSame([null, null, null, null], [$progress->getText(), $progress->getPrefix(), $progress->getSuffix(), $progress->getSectionHref()]);
    }

    public function testANoteIsSerializedWithItsAnchor(): void
    {
        $note = (new BookNote())
            ->setBook($this->book())
            ->setUser($this->user())
            ->setCfi('epubcfi(/6/8!/4/2,/1:0,/1:12)')
            ->setText('highlighted text')
            ->setNote('A comment')
            ->setColor('#4caf50')
            ->setChapter('Chapter 3')
            ->setPrefix('text before it')
            ->setSuffix('text after it')
            ->setSectionHref('OEBPS/Text/chapter3.xhtml');
        (new \ReflectionProperty(BookNote::class, 'id'))->setValue($note, 41);

        $data = $this->normalize($note, 'book:note');

        $this->assertSame([
            'cfi' => 'epubcfi(/6/8!/4/2,/1:0,/1:12)',
            'chapter' => 'Chapter 3',
            'color' => '#4caf50',
            'created' => null,
            'id' => 41,
            'note' => 'A comment',
            'prefix' => 'text before it',
            'section_href' => 'OEBPS/Text/chapter3.xhtml',
            'suffix' => 'text after it',
            'text' => 'highlighted text',
        ], self::sorted($data));
        $this->assertArrayNotHasKey('section_index', $data);
        $this->assertArrayNotHasKey('book_id', $data);
        $this->assertArrayNotHasKey('user_id', $data);
    }

    public function testANoteWithoutAnchorIsSerializedWithNullAnchorFields(): void
    {
        $data = $this->normalize((new BookNote())->setCfi('epubcfi(/6/8!/4/2,/1:0,/1:12)'), 'book:note');

        foreach (['prefix', 'suffix', 'section_href'] as $key) {
            $this->assertArrayHasKey($key, $data);
            $this->assertNull($data[$key]);
        }
    }

    public function testABookmarkIsSerializedWithItsTextAndAnchor(): void
    {
        $bookmark = (new BookBookmark())
            ->setBook($this->book())
            ->setUser($this->user())
            ->setCfi('epubcfi(/6/8!/4/2/1:0)')
            ->setLabel('The duel')
            ->setChapter('Chapter 3')
            ->setFraction(0.25)
            ->setText('text after the point')
            ->setPrefix('text before it')
            ->setSuffix('text further on')
            ->setSectionHref('OEBPS/Text/chapter3.xhtml');
        (new \ReflectionProperty(BookBookmark::class, 'id'))->setValue($bookmark, 31);

        $data = $this->normalize($bookmark, 'book:bookmark');

        $this->assertSame([
            'cfi' => 'epubcfi(/6/8!/4/2/1:0)',
            'chapter' => 'Chapter 3',
            'created' => null,
            'fraction' => 0.25,
            'id' => 31,
            'label' => 'The duel',
            'prefix' => 'text before it',
            'section_href' => 'OEBPS/Text/chapter3.xhtml',
            'suffix' => 'text further on',
            'text' => 'text after the point',
        ], self::sorted($data));
    }

    public function testTheAnchorOfANoteIsNotPartOfTheBookmarkGroupOfAnotherEntity(): void
    {
        // The trait getters are in both groups; the own fields of each entity stay in their own group
        $note = (new BookNote())->setCfi('epubcfi(/6/8!/4/2,/1:0,/1:12)')->setText('highlighted text')->setPrefix('text before it');

        $this->assertSame(['prefix' => 'text before it', 'section_href' => null, 'suffix' => null], self::sorted($this->normalize($note, 'book:bookmark')));
    }

    public function testAProgressIsSerializedWithTheAnchorOfItsPosition(): void
    {
        // GET /books/{book} serializes the book, and with it the progress, without groups: the reader gets the anchor
        // of the saved position from there
        $progress = (new BookProgress())
            ->setBook($this->book())
            ->setUser($this->user())
            ->setPosition('epubcfi(/6/8!/4/2/1:0)')
            ->setFraction(0.25)
            ->setAnchor('text after the position', 'text before it', 'OEBPS/Text/chapter3.xhtml');

        $data = $this->normalize($progress, null);

        $this->assertSame('epubcfi(/6/8!/4/2/1:0)', $data['position'] ?? null);
        $this->assertSame('text after the position', $data['text'] ?? null);
        $this->assertSame('text before it', $data['prefix'] ?? null);
        $this->assertSame('OEBPS/Text/chapter3.xhtml', $data['section_href'] ?? null);
        $this->assertArrayNotHasKey('book', $data);
        $this->assertArrayNotHasKey('user', $data);
    }

    public function testTheSnakeCaseBodyOfANoteFillsTheSectionHref(): void
    {
        $input = $this->serializer()->deserialize(
            '{"cfi": "epubcfi(/6/8!/4/2,/1:0,/1:12)", "section_href": "OEBPS/x.xhtml"}',
            NoteInput::class,
            'json',
        );

        $this->assertInstanceOf(NoteInput::class, $input);
        $this->assertSame('epubcfi(/6/8!/4/2,/1:0,/1:12)', $input->cfi);
        $this->assertSame('OEBPS/x.xhtml', $input->sectionHref);
        $this->assertSame('#ffeb3b', $input->color, 'Fields left out keep their defaults');
        $this->assertNull($input->text);
        $this->assertNull($input->note);
        $this->assertNull($input->prefix);
        $this->assertNull($input->suffix);
    }

    public function testTheSnakeCaseBodiesFillEveryInput(): void
    {
        $serializer = $this->serializer();

        $bookmark = $serializer->deserialize(
            '{"cfi": "epubcfi(/6/8!/4/2/1:0)", "label": "The duel", "chapter": "Chapter 3", "fraction": 0.25, "text": "after", "prefix": "before", "suffix": "further", "section_href": "OEBPS/x.xhtml"}',
            BookmarkInput::class,
            'json',
        );
        $this->assertEquals(new BookmarkInput('epubcfi(/6/8!/4/2/1:0)', 'The duel', 'Chapter 3', 0.25, 'after', 'before', 'further', 'OEBPS/x.xhtml'), $bookmark);

        $bookmarkUpdate = $serializer->deserialize('{"cfi": "epubcfi(/6/8!/4/2/1:0)", "section_href": "OEBPS/y.xhtml"}', BookmarkUpdateInput::class, 'json');
        $this->assertEquals(new BookmarkUpdateInput(cfi: 'epubcfi(/6/8!/4/2/1:0)', sectionHref: 'OEBPS/y.xhtml'), $bookmarkUpdate);

        $noteUpdate = $serializer->deserialize('{"note": "", "section_href": "OEBPS/y.xhtml"}', NoteUpdateInput::class, 'json');
        $this->assertEquals(new NoteUpdateInput(note: '', sectionHref: 'OEBPS/y.xhtml'), $noteUpdate);
        $this->assertSame('', $noteUpdate->note, 'An empty comment is not the same as a comment left out');

        $position = $serializer->deserialize(
            '{"position": "epubcfi(/6/8!/4/2/1:0)", "current": 10, "total": 200, "fraction": 0.05, "update": false, "text": "after", "prefix": "before", "section_href": "OEBPS/x.xhtml"}',
            PositionInput::class,
            'json',
        );
        $this->assertEquals(new PositionInput('epubcfi(/6/8!/4/2/1:0)', 10, 200, 0.05, false, 'after', 'before', 'OEBPS/x.xhtml'), $position);
    }

    public function testAPositionBodyWithoutUpdateCountsAsARead(): void
    {
        $position = $this->serializer()->deserialize('{"position": "epubcfi(/6/8!/4/2/1:0)"}', PositionInput::class, 'json');

        $this->assertInstanceOf(PositionInput::class, $position);
        $this->assertTrue($position->update);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $data): array
    {
        ksort($data);

        return $data;
    }
}
