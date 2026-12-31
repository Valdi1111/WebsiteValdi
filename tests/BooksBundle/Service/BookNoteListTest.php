<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\NoteListQuery;
use App\BooksBundle\Repository\BookNoteRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookNoteList;
use App\CoreBundle\Entity\User;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;

/**
 * The notes of a user grouped by book (BookNoteList): the book with the newest note first, the notes of each in reading
 * order, read from their CFIs; the pages, which can cut a book; the counts with and without a search; what a group says
 * of its book.
 */
class BookNoteListTest extends TestCase
{
    /** @var array<int, BookNote> */
    private array $notes = [];
    /** @var list<list<int>> the ids of each findWithBooks() */
    private array $read = [];
    private int $counts = 0;

    private function book(int $id, ?string $title, bool $cover = false): Book
    {
        $book = (new Book())->setUrl("/Saga/Vol $id.epub");
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);
        if ($title !== null) {
            $book->setBookMetadata((new BookMetadata())->setTitle($title)->setCreator('A. Writer')->setCoverEntry($cover ? 'cover.jpg' : null, 'abc'));
        }

        return $book;
    }

    private function note(int $id, Book $book, string $cfi): void
    {
        $note = (new BookNote())->setBook($book)->setCfi($cfi);
        (new \ReflectionProperty(BookNote::class, 'id'))->setValue($note, $id);
        $this->notes[$id] = $note;
    }

    private function list(): BookNoteList
    {
        $repository = $this->createStub(BookNoteRepository::class);
        // The ids as strings, as a scalar result may give them
        $repository->method('search')->willReturnCallback(fn (): array => array_map(static fn (BookNote $note): array => [
            'id' => $note->getId(), 'bookId' => (string) $note->getBookId(), 'cfi' => (string) $note->getCfi(),
        ], array_values($this->notes)));
        $repository->method('findWithBooks')->willReturnCallback(function (array $ids): array {
            $this->read[] = $ids;

            return array_intersect_key($this->notes, array_flip($ids));
        });
        $repository->method('countInLibrary')->willReturnCallback(function (): int {
            ++$this->counts;

            return 42;
        });
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturn(true);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "/$filter/$path");

        return new BookNoteList($repository, new BookCoverUrlGenerator($cacheManager));
    }

    /**
     * @param list<array{book: array{id: int}, notes: list<BookNote>}> $groups
     * @return array<int, list<int>> the ids of the notes by book
     */
    private static function ids(array $groups): array
    {
        return array_combine(
            array_map(static fn (array $group): int => $group['book']['id'], $groups),
            array_map(static fn (array $group): array => array_map(static fn (BookNote $note): int => $note->getId(), $group['notes']), $groups),
        );
    }

    private function twoBooks(): void
    {
        $first = $this->book(5, 'Saga 1', true);
        $second = $this->book(7, 'Saga 2');
        $this->note(1, $first, 'epubcfi(/6/10!/4/2,/1:0,/1:12)');
        $this->note(2, $second, 'epubcfi(/6/8!/4/2,/1:0,/1:12)');
        $this->note(3, $first, 'epubcfi(/6/8!/4/10/1:3)');
        $this->note(4, $first, 'epubcfi(/6/8!/4,/8/1:26,/14/1:234)');
        $this->note(5, $first, 'epubcfi(/6/8!/4/2[page_10]/4,/1:7,/1:9)');
        $this->note(6, $first, 'epubcfi(/6/8!/4/10,/1:20,/1:30)');
    }

    public function testTheBookWithTheNewestNoteFirstAndItsNotesInReadingOrder(): void
    {
        $this->twoBooks();

        $page = $this->list()->page(new Library(), new User(), new NoteListQuery());

        $this->assertSame([5 => [5, 4, 3, 6, 1], 7 => [2]], self::ids($page['groups']));
        $this->assertSame(6, $page['notes_count']);
        $this->assertSame(6, $page['total_count']);
        $this->assertSame(0, $this->counts, 'Nothing narrows the list: no other count');
        $this->assertSame(['id' => 5, 'title' => 'Saga 1', 'creator' => 'A. Writer', 'cover_url' => '/books_thumb/5?v=abc'], $page['groups'][0]['book']);
        $this->assertNull($page['groups'][1]['book']['cover_url']);
    }

    public function testThePagesCutABook(): void
    {
        $this->twoBooks();
        $list = $this->list();

        $first = $list->page(new Library(), new User(), new NoteListQuery(limit: 3));
        $second = $list->page(new Library(), new User(), new NoteListQuery(limit: 3, offset: 3));

        $this->assertSame([5 => [5, 4, 3]], self::ids($first['groups']));
        $this->assertSame([5 => [6, 1], 7 => [2]], self::ids($second['groups']));
        $this->assertSame([[5, 4, 3], [6, 1, 2]], $this->read, 'Only the notes of the page are read');
        $this->assertSame([5 => [5, 4, 3, 6, 1], 7 => [2]], self::ids($list->all(new Library(), new User(), new NoteListQuery(limit: 3))), 'The export has every note');
    }

    public function testTheTotalOfASearch(): void
    {
        $this->twoBooks();

        $page = $this->list()->page(new Library(), new User(), new NoteListQuery(q: 'sword'));

        $this->assertSame(6, $page['notes_count']);
        $this->assertSame(42, $page['total_count']);
    }

    public function testABookWithoutATitleIsNamedAfterItsFile(): void
    {
        $this->note(1, $this->book(5, null), 'epubcfi(/6/8!/4/2,/1:0,/1:12)');

        $page = $this->list()->page(new Library(), new User(), new NoteListQuery());

        $this->assertSame(['id' => 5, 'title' => 'Vol 5', 'creator' => null, 'cover_url' => null], $page['groups'][0]['book']);
    }

    public function testNoNotes(): void
    {
        $this->assertSame(['groups' => [], 'notes_count' => 0, 'total_count' => 0], $this->list()->page(new Library(), new User(), new NoteListQuery()));
        $this->assertSame([], $this->read);
    }
}
