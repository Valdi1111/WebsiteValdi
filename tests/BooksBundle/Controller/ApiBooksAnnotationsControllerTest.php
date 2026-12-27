<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBooksController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\BookmarkInput;
use App\BooksBundle\Model\Api\BookmarkUpdateInput;
use App\BooksBundle\Model\Api\NoteInput;
use App\BooksBundle\Model\Api\NoteUpdateInput;
use App\BooksBundle\Model\Api\PositionInput;
use App\BooksBundle\Service\BookFileLocator;
use App\CoreBundle\Entity\User;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The bookmark, note and reading position actions of ApiBooksController, with the text anchor (TextAnchorTrait) the
 * reader uses to find them again when their CFI no longer points to the same text:
 * - bookmarks: add stores the CFI, label, chapter, fraction and the anchor; edit changes only the fields it is given;
 *   a bookmark of another user or of another book is refused and left as it was;
 * - notes: add stores the anchor and the colour; edit changes the colour alone, clears the comment with an empty
 *   string, moves the CFI with its anchor; the same ownership checks;
 * - position: the progress is created when missing, the anchor is stored and replaced as a whole, "update: false"
 *   leaves last_read alone; mark-read and mark-unread clear the position and its anchor, mark-read of a book never
 *   opened leaves it without last_read, and mark-unread creates nothing for it.
 *
 * The actions are called directly, like in ApiBooksAddControllerTest: no database, the entity manager is a stub that
 * counts the flushes and the serializer a stub that records what the action answers with.
 */
class ApiBooksAnnotationsControllerTest extends TestCase
{
    private const int USER_ID = 11;
    private const int OTHER_USER_ID = 12;
    private const int BOOK_ID = 7;
    private const int OTHER_BOOK_ID = 8;

    private User $user;
    private Book $book;

    private int $flushes = 0;

    /** @var list<object> */
    private array $persisted = [];

    /** @var list<array{mixed, array<string, mixed>}> data and context of each SerializerInterface::serialize() */
    private array $serialized = [];

    protected function setUp(): void
    {
        $this->user = $this->createUser(self::USER_ID);
        $this->book = $this->createBook(self::BOOK_ID);
    }

    private function createUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function createBook(int $id): Book
    {
        $book = (new Book())->setUrl(sprintf('/Saga/Vol %d.epub', $id));
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);

        return $book;
    }

    private function controller(): ApiBooksController
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(function (mixed $data, string $format, array $context = []): string {
            $this->serialized[] = [$data, $context];

            return '{}';
        });
        $container = new Container();
        $container->set('serializer', $serializer);

        $controller = new ApiBooksController($entityManager, new BookFileLocator());
        $controller->setLibrary((new Library())->setName('Test library'));
        $controller->setContainer($container);

        return $controller;
    }

    /**
     * The answer of an action is the given entity, serialized in the given group.
     */
    private function assertAnswersWith(object $entity, string $group, Response $response): void
    {
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $this->serialized);
        [$data, $context] = $this->serialized[0];
        $this->assertSame($entity, $data);
        $this->assertSame([$group], $context['groups'] ?? null);
    }

    /**
     * The answer of the position and mark actions is the id of the book.
     */
    private function assertAnswersWithTheBookId(Response $response): void
    {
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $this->serialized);
        $this->assertSame(['id' => self::BOOK_ID], $this->serialized[0][0]);
    }

    private function bookmark(?User $user = null, ?Book $book = null): BookBookmark
    {
        $bookmark = (new BookBookmark())
            ->setUser($user ?? $this->user)
            ->setCfi('epubcfi(/6/8!/4/2/1:0)')
            ->setLabel('Old label')
            ->setChapter('Chapter 3')
            ->setFraction(0.25)
            ->setText('old text after the point')
            ->setPrefix('old prefix')
            ->setSuffix('old suffix')
            ->setSectionHref('OEBPS/Text/chapter3.xhtml');
        (new \ReflectionProperty(BookBookmark::class, 'id'))->setValue($bookmark, 31);
        ($book ?? $this->book)->addBookBookmark($bookmark);

        return $bookmark;
    }

    private function note(?User $user = null, ?Book $book = null): BookNote
    {
        $note = (new BookNote())
            ->setUser($user ?? $this->user)
            ->setCfi('epubcfi(/6/8!/4/2,/1:0,/1:12)')
            ->setText('highlighted text')
            ->setNote('Old comment')
            ->setColor('#ffeb3b')
            ->setChapter('Chapter 3')
            ->setPrefix('old prefix')
            ->setSuffix('old suffix')
            ->setSectionHref('OEBPS/Text/chapter3.xhtml');
        (new \ReflectionProperty(BookNote::class, 'id'))->setValue($note, 41);
        ($book ?? $this->book)->addBookNote($note);

        return $note;
    }

    /**
     * A progress as the database gives it back: the collection of the book is indexed by user id (indexBy), which
     * Book::addBookProgress() alone does not do.
     */
    private function progress(): BookProgress
    {
        $progress = (new BookProgress())
            ->setUser($this->user)
            ->setBook($this->book)
            ->setPosition('epubcfi(/6/8!/4/2/1:0)')
            ->setCurrent(10)
            ->setTotal(200)
            ->setFraction(0.05)
            ->setText('old text after the position')
            ->setPrefix('old prefix')
            ->setSuffix('old suffix')
            ->setSectionHref('OEBPS/Text/chapter3.xhtml')
            ->setLastRead(new \DateTime('2020-01-01 10:00:00'));
        (new \ReflectionProperty(Book::class, 'bookProgresses'))->setValue($this->book, new ArrayCollection([self::USER_ID => $progress]));

        return $progress;
    }

    /**
     * @return array<string, mixed>
     */
    private static function bookmarkState(BookBookmark $bookmark): array
    {
        return [
            'cfi' => $bookmark->getCfi(),
            'label' => $bookmark->getLabel(),
            'chapter' => $bookmark->getChapter(),
            'fraction' => $bookmark->getFraction(),
            'text' => $bookmark->getText(),
            'prefix' => $bookmark->getPrefix(),
            'suffix' => $bookmark->getSuffix(),
            'section_href' => $bookmark->getSectionHref(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function noteState(BookNote $note): array
    {
        return [
            'cfi' => $note->getCfi(),
            'text' => $note->getText(),
            'note' => $note->getNote(),
            'color' => $note->getColor(),
            'chapter' => $note->getChapter(),
            'prefix' => $note->getPrefix(),
            'suffix' => $note->getSuffix(),
            'section_href' => $note->getSectionHref(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function progressState(BookProgress $progress): array
    {
        return [
            'position' => $progress->getPosition(),
            'current' => $progress->getCurrent(),
            'total' => $progress->getTotal(),
            'fraction' => $progress->getFraction(),
            'text' => $progress->getText(),
            'prefix' => $progress->getPrefix(),
            'suffix' => $progress->getSuffix(),
            'section_href' => $progress->getSectionHref(),
        ];
    }

    // Bookmarks

    public function testAddingABookmarkStoresItsPlaceAndItsAnchor(): void
    {
        $response = $this->controller()->apiBooksIdBookmarksAdd(new BookmarkInput(
            cfi: 'epubcfi(/6/10!/4/6/1:14)',
            label: 'The duel',
            chapter: 'Chapter 4',
            fraction: 0.42,
            text: 'the text that follows the bookmarked point',
            prefix: 'what comes right before',
            suffix: 'what comes right after',
            sectionHref: 'OEBPS/Text/chapter4.xhtml',
        ), $this->user, $this->book);

        $this->assertCount(1, $this->book->getBookBookmarks());
        $bookmark = $this->book->getBookBookmarks()->first();
        $this->assertInstanceOf(BookBookmark::class, $bookmark);
        $this->assertSame($this->user, $bookmark->getUser());
        $this->assertSame($this->book, $bookmark->getBook());
        $this->assertSame([
            'cfi' => 'epubcfi(/6/10!/4/6/1:14)',
            'label' => 'The duel',
            'chapter' => 'Chapter 4',
            'fraction' => 0.42,
            'text' => 'the text that follows the bookmarked point',
            'prefix' => 'what comes right before',
            'suffix' => 'what comes right after',
            'section_href' => 'OEBPS/Text/chapter4.xhtml',
        ], self::bookmarkState($bookmark));
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWith($bookmark, 'book:bookmark', $response);
    }

    public function testABookmarkCanBeAddedWithoutAnchor(): void
    {
        $this->controller()->apiBooksIdBookmarksAdd(new BookmarkInput(cfi: 'epubcfi(/6/10!/4/6/1:14)'), $this->user, $this->book);

        $bookmark = $this->book->getBookBookmarks()->first();
        $this->assertInstanceOf(BookBookmark::class, $bookmark);
        $this->assertSame([
            'cfi' => 'epubcfi(/6/10!/4/6/1:14)',
            'label' => null,
            'chapter' => null,
            'fraction' => 0.0,
            'text' => null,
            'prefix' => null,
            'suffix' => null,
            'section_href' => null,
        ], self::bookmarkState($bookmark));
    }

    public function testEditingABookmarkMovesItAndKeepsTheFieldsLeftOut(): void
    {
        $bookmark = $this->bookmark();

        $response = $this->controller()->apiBooksIdBookmarksEdit(new BookmarkUpdateInput(
            cfi: 'epubcfi(/6/12!/4/2/1:3)',
            sectionHref: 'OEBPS/Text/chapter5.xhtml',
        ), $this->user, $this->book, $bookmark);

        $this->assertSame([
            'cfi' => 'epubcfi(/6/12!/4/2/1:3)',
            'label' => 'Old label',
            'chapter' => 'Chapter 3',
            'fraction' => 0.25,
            'text' => 'old text after the point',
            'prefix' => 'old prefix',
            'suffix' => 'old suffix',
            'section_href' => 'OEBPS/Text/chapter5.xhtml',
        ], self::bookmarkState($bookmark));
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWith($bookmark, 'book:bookmark', $response);
    }

    public function testEditingABookmarkCompletesItsAnchor(): void
    {
        $bookmark = $this->bookmark();

        $this->controller()->apiBooksIdBookmarksEdit(new BookmarkUpdateInput(
            fraction: 0.5,
            text: 'new text after the point',
            prefix: 'new prefix',
            suffix: 'new suffix',
        ), $this->user, $this->book, $bookmark);

        $this->assertSame([
            'cfi' => 'epubcfi(/6/8!/4/2/1:0)',
            'label' => 'Old label',
            'chapter' => 'Chapter 3',
            'fraction' => 0.5,
            'text' => 'new text after the point',
            'prefix' => 'new prefix',
            'suffix' => 'new suffix',
            'section_href' => 'OEBPS/Text/chapter3.xhtml',
        ], self::bookmarkState($bookmark));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function labels(): iterable
    {
        yield 'another text' => ['The duel', 'The duel'];
        yield 'an empty text clears it' => ['', null];
    }

    #[DataProvider('labels')]
    public function testEditingTheLabelOfABookmarkKeepsEverythingElse(string $label, ?string $saved): void
    {
        $bookmark = $this->bookmark();
        $expected = array_replace(self::bookmarkState($bookmark), ['label' => $saved]);

        $response = $this->controller()->apiBooksIdBookmarksEdit(new BookmarkUpdateInput(label: $label), $this->user, $this->book, $bookmark);

        $this->assertSame($expected, self::bookmarkState($bookmark));
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWith($bookmark, 'book:bookmark', $response);
    }

    public function testEditingABookmarkWithNothingChangesNothing(): void
    {
        $bookmark = $this->bookmark();
        $before = self::bookmarkState($bookmark);

        $this->controller()->apiBooksIdBookmarksEdit(new BookmarkUpdateInput(), $this->user, $this->book, $bookmark);

        $this->assertSame($before, self::bookmarkState($bookmark));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function foreignAnnotations(): iterable
    {
        yield 'of another user' => [true, false];
        yield 'of another book' => [false, true];
        yield 'of another user and another book' => [true, true];
    }

    #[DataProvider('foreignAnnotations')]
    public function testEditingABookmarkThatIsNotTheUsersOnThisBookIsDenied(bool $otherUser, bool $otherBook): void
    {
        $bookmark = $this->bookmark(
            $otherUser ? $this->createUser(self::OTHER_USER_ID) : null,
            $otherBook ? $this->createBook(self::OTHER_BOOK_ID) : null,
        );
        $before = self::bookmarkState($bookmark);

        try {
            $this->controller()->apiBooksIdBookmarksEdit(new BookmarkUpdateInput(
                cfi: 'epubcfi(/6/12!/4/2/1:3)',
                fraction: 0.9,
                text: 'new text',
                prefix: 'new prefix',
                suffix: 'new suffix',
                sectionHref: 'OEBPS/Text/chapter5.xhtml',
                label: 'New label',
            ), $this->user, $this->book, $bookmark);
            $this->fail('The bookmark must not be edited.');
        } catch (AccessDeniedException) {
        }
        $this->assertSame($before, self::bookmarkState($bookmark), 'The bookmark is left as it was');
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->serialized);
    }

    // Notes

    public function testAddingANoteStoresItsAnchorAndColour(): void
    {
        $response = $this->controller()->apiBooksIdNotesAdd(new NoteInput(
            cfi: 'epubcfi(/6/10!/4/6,/1:14,/1:40)',
            text: 'the highlighted words',
            note: 'A comment',
            color: '#4caf50',
            chapter: 'Chapter 4',
            prefix: 'what comes right before',
            suffix: 'what comes right after',
            sectionHref: 'OEBPS/Text/chapter4.xhtml',
        ), $this->user, $this->book);

        $this->assertCount(1, $this->book->getBookNotes());
        $note = $this->book->getBookNotes()->first();
        $this->assertInstanceOf(BookNote::class, $note);
        $this->assertSame($this->user, $note->getUser());
        $this->assertSame($this->book, $note->getBook());
        $this->assertSame([
            'cfi' => 'epubcfi(/6/10!/4/6,/1:14,/1:40)',
            'text' => 'the highlighted words',
            'note' => 'A comment',
            'color' => '#4caf50',
            'chapter' => 'Chapter 4',
            'prefix' => 'what comes right before',
            'suffix' => 'what comes right after',
            'section_href' => 'OEBPS/Text/chapter4.xhtml',
        ], self::noteState($note));
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWith($note, 'book:note', $response);
    }

    public function testANoteCanBeAddedWithItsCfiAlone(): void
    {
        $this->controller()->apiBooksIdNotesAdd(new NoteInput(cfi: 'epubcfi(/6/10!/4/6,/1:14,/1:40)'), $this->user, $this->book);

        $note = $this->book->getBookNotes()->first();
        $this->assertInstanceOf(BookNote::class, $note);
        $this->assertSame([
            'cfi' => 'epubcfi(/6/10!/4/6,/1:14,/1:40)',
            'text' => null,
            'note' => null,
            'color' => '#ffeb3b',
            'chapter' => null,
            'prefix' => null,
            'suffix' => null,
            'section_href' => null,
        ], self::noteState($note));
    }

    public function testEditingTheColourOfANoteKeepsEverythingElse(): void
    {
        $note = $this->note();
        $expected = array_replace(self::noteState($note), ['color' => '#2196f3']);

        $response = $this->controller()->apiBooksIdNotesEdit(new NoteUpdateInput(color: '#2196f3'), $this->user, $this->book, $note);

        $this->assertSame($expected, self::noteState($note));
        $this->assertSame('Old comment', $note->getNote());
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWith($note, 'book:note', $response);
    }

    public function testEditingTheCommentOfANoteKeepsEverythingElse(): void
    {
        $note = $this->note();
        $expected = array_replace(self::noteState($note), ['note' => 'New comment']);

        $this->controller()->apiBooksIdNotesEdit(new NoteUpdateInput(note: 'New comment'), $this->user, $this->book, $note);

        $this->assertSame($expected, self::noteState($note));
    }

    public function testAnEmptyCommentClearsTheCommentOfANote(): void
    {
        $note = $this->note();
        $expected = array_replace(self::noteState($note), ['note' => null]);

        $this->controller()->apiBooksIdNotesEdit(new NoteUpdateInput(note: ''), $this->user, $this->book, $note);

        $this->assertNull($note->getNote());
        $this->assertSame($expected, self::noteState($note));
    }

    public function testEditingANoteMovesItsCfiAndItsAnchor(): void
    {
        $note = $this->note();

        $this->controller()->apiBooksIdNotesEdit(new NoteUpdateInput(
            cfi: 'epubcfi(/6/12!/4/2,/1:3,/1:15)',
            prefix: 'new prefix',
            suffix: 'new suffix',
            sectionHref: 'OEBPS/Text/chapter5.xhtml',
        ), $this->user, $this->book, $note);

        $this->assertSame([
            'cfi' => 'epubcfi(/6/12!/4/2,/1:3,/1:15)',
            'text' => 'highlighted text',
            'note' => 'Old comment',
            'color' => '#ffeb3b',
            'chapter' => 'Chapter 3',
            'prefix' => 'new prefix',
            'suffix' => 'new suffix',
            'section_href' => 'OEBPS/Text/chapter5.xhtml',
        ], self::noteState($note));
    }

    public function testEditingANoteWithNothingChangesNothing(): void
    {
        $note = $this->note();
        $before = self::noteState($note);

        $this->controller()->apiBooksIdNotesEdit(new NoteUpdateInput(), $this->user, $this->book, $note);

        $this->assertSame($before, self::noteState($note));
    }

    #[DataProvider('foreignAnnotations')]
    public function testEditingANoteThatIsNotTheUsersOnThisBookIsDenied(bool $otherUser, bool $otherBook): void
    {
        $note = $this->note(
            $otherUser ? $this->createUser(self::OTHER_USER_ID) : null,
            $otherBook ? $this->createBook(self::OTHER_BOOK_ID) : null,
        );
        $before = self::noteState($note);

        try {
            $this->controller()->apiBooksIdNotesEdit(new NoteUpdateInput(
                note: '',
                color: '#2196f3',
                cfi: 'epubcfi(/6/12!/4/2,/1:3,/1:15)',
                prefix: 'new prefix',
                suffix: 'new suffix',
                sectionHref: 'OEBPS/Text/chapter5.xhtml',
            ), $this->user, $this->book, $note);
            $this->fail('The note must not be edited.');
        } catch (AccessDeniedException) {
        }
        $this->assertSame($before, self::noteState($note), 'The note is left as it was');
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->serialized);
    }

    // Reading position

    public function testTheFirstPositionCreatesTheProgressWithItsAnchor(): void
    {
        $started = new \DateTime();

        $response = $this->controller()->apiBooksIdPosition(new PositionInput(
            position: 'epubcfi(/6/10!/4/6/1:14)',
            current: 42,
            total: 200,
            fraction: 0.21,
            text: 'the text that follows the position',
            prefix: 'what comes right before',
            sectionHref: 'OEBPS/Text/chapter4.xhtml',
        ), $this->user, $this->book);

        $this->assertCount(1, $this->book->getBookProgresses());
        $progress = $this->book->getBookProgresses()->first();
        $this->assertInstanceOf(BookProgress::class, $progress);
        $this->assertSame($this->user, $progress->getUser());
        $this->assertSame($this->book, $progress->getBook());
        $this->assertSame([
            'position' => 'epubcfi(/6/10!/4/6/1:14)',
            'current' => 42,
            'total' => 200,
            'fraction' => 0.21,
            'text' => 'the text that follows the position',
            'prefix' => 'what comes right before',
            'suffix' => null,
            'section_href' => 'OEBPS/Text/chapter4.xhtml',
        ], self::progressState($progress));
        $this->assertGreaterThanOrEqual($started->getTimestamp(), $progress->getLastRead()->getTimestamp());
        $this->assertSame(1, $this->flushes);
        $this->assertSame([], $this->persisted, 'The progress is saved through the book (cascade)');
        $this->assertAnswersWithTheBookId($response);
    }

    public function testASecondPositionReplacesTheAnchorOfTheSameProgress(): void
    {
        $progress = $this->progress();
        $before = $progress->getLastRead();

        $this->controller()->apiBooksIdPosition(new PositionInput(
            position: 'epubcfi(/6/12!/4/2/1:3)',
            current: 60,
            total: 210,
            fraction: 0.3,
            text: 'new text after the position',
            prefix: 'new prefix',
            sectionHref: 'OEBPS/Text/chapter5.xhtml',
        ), $this->user, $this->book);

        $this->assertCount(1, $this->book->getBookProgresses(), 'No second progress for the same user');
        $this->assertSame($progress, $this->book->getBookProgress($this->user));
        $this->assertSame([
            'position' => 'epubcfi(/6/12!/4/2/1:3)',
            'current' => 60,
            'total' => 210,
            'fraction' => 0.3,
            'text' => 'new text after the position',
            'prefix' => 'new prefix',
            'suffix' => null,
            'section_href' => 'OEBPS/Text/chapter5.xhtml',
        ], self::progressState($progress));
        $this->assertGreaterThan($before->getTimestamp(), $progress->getLastRead()->getTimestamp(), 'This read is the latest one');
        $this->assertSame(1, $this->flushes);
    }

    public function testAPositionWithoutAnchorDropsTheOldAnchor(): void
    {
        $progress = $this->progress();

        $this->controller()->apiBooksIdPosition(new PositionInput(position: 'epubcfi(/6/12!/4/2/1:3)', current: 60, total: 210, fraction: 0.3), $this->user, $this->book);

        $this->assertSame([
            'position' => 'epubcfi(/6/12!/4/2/1:3)',
            'current' => 60,
            'total' => 210,
            'fraction' => 0.3,
            'text' => null,
            'prefix' => null,
            'suffix' => null,
            'section_href' => null,
        ], self::progressState($progress), 'The anchor of another position must not stay behind');
    }

    public function testAPositionThatIsNotAReadLeavesLastReadAlone(): void
    {
        $progress = $this->progress();
        $before = $progress->getLastRead();

        $response = $this->controller()->apiBooksIdPosition(new PositionInput(
            position: 'epubcfi(/6/12!/4/2/1:3)',
            current: 60,
            total: 210,
            fraction: 0.3,
            update: false,
            text: 'new text after the position',
            prefix: 'new prefix',
            sectionHref: 'OEBPS/Text/chapter5.xhtml',
        ), $this->user, $this->book);

        $this->assertSame($before, $progress->getLastRead());
        $this->assertSame('2020-01-01 10:00:00', $progress->getLastRead()->format('Y-m-d H:i:s'));
        $this->assertSame('epubcfi(/6/12!/4/2/1:3)', $progress->getPosition(), 'The position itself is still saved');
        $this->assertSame('new text after the position', $progress->getText());
        $this->assertSame('OEBPS/Text/chapter5.xhtml', $progress->getSectionHref());
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWithTheBookId($response);
    }

    public function testTheFirstPositionThatIsNotAReadLeavesTheBookWithoutLastRead(): void
    {
        $this->controller()->apiBooksIdPosition(new PositionInput(position: 'epubcfi(/6/12!/4/2/1:3)', current: 60, total: 210, fraction: 0.3, update: false), $this->user, $this->book);

        $progress = $this->book->getBookProgresses()->first();
        $this->assertInstanceOf(BookProgress::class, $progress);
        $this->assertSame(0.3, $progress->getFraction());
        $this->assertNull($progress->getLastRead());
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function marks(): iterable
    {
        yield 'read' => ['read', 1.0];
        yield 'unread' => ['unread', 0.0];
    }

    #[DataProvider('marks')]
    public function testMarkingABookClearsThePositionAndItsAnchor(string $type, float $fraction): void
    {
        $progress = $this->progress();
        $before = $progress->getLastRead();

        $response = $this->controller()->apiBooksIdMarkRead($this->user, $this->book, $type);

        $this->assertCount(1, $this->book->getBookProgresses());
        $this->assertSame([
            'position' => null,
            'current' => 0,
            'total' => 200,
            'fraction' => $fraction,
            'text' => null,
            'prefix' => null,
            'suffix' => null,
            'section_href' => null,
        ], self::progressState($progress));
        $this->assertSame($before, $progress->getLastRead());
        $this->assertSame(1, $this->flushes);
        $this->assertAnswersWithTheBookId($response);
    }

    public function testMarkingABookNeverOpenedAsReadCreatesItsProgress(): void
    {
        $this->controller()->apiBooksIdMarkRead($this->user, $this->book, 'read');

        $this->assertCount(1, $this->book->getBookProgresses());
        $progress = $this->book->getBookProgresses()->first();
        $this->assertInstanceOf(BookProgress::class, $progress);
        $this->assertSame($this->user, $progress->getUser());
        $this->assertSame([
            'position' => null,
            'current' => 0,
            'total' => 0,
            'fraction' => 1.0,
            'text' => null,
            'prefix' => null,
            'suffix' => null,
            'section_href' => null,
        ], self::progressState($progress));
        $this->assertNull($progress->getLastRead(), 'The book was not read now: it must not go on top of "Recently read"');
        $this->assertSame(1, $this->flushes);
    }

    public function testMarkingABookNeverOpenedAsUnreadLeavesItWithoutProgress(): void
    {
        $response = $this->controller()->apiBooksIdMarkRead($this->user, $this->book, 'unread');

        $this->assertCount(0, $this->book->getBookProgresses());
        $this->assertSame(0, $this->flushes);
        $this->assertAnswersWithTheBookId($response);
    }
}
