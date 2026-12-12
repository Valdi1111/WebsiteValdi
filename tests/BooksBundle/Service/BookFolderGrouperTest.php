<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Service\BookFolderGrouper;
use PHPUnit\Framework\TestCase;

/**
 * The groups of the shelf page and of the books in no shelf (BookFolderGrouper):
 * - in a shelf: the books right in the shelf folder first, in a group named after the shelf, then one group per
 *   first folder below it, in natural order ("Part 2" before "Part 10"), deeper books in the group of their first
 *   folder, a book outside the shelf folder in the first group, no empty group, the books of each group in the given
 *   order;
 * - at the library root ("/", the books in no shelf): a first group without a name on the folder "/", then the
 *   first-level folders.
 */
class BookFolderGrouperTest extends TestCase
{
    private function book(string $url): Book
    {
        return (new Book())->setUrl($url);
    }

    /**
     * The groups with the paths of their books instead of the books
     *
     * @param list<array{name: ?string, folder: string, books: list<Book>}> $groups
     * @return list<array{name: ?string, folder: string, books: list<?string>}>
     */
    private static function paths(array $groups): array
    {
        return array_map(static fn (array $group): array => [
            'name' => $group['name'],
            'folder' => $group['folder'],
            'books' => array_map(static fn (Book $book): ?string => $book->getUrl(), $group['books']),
        ], $groups);
    }

    public function testTheGroupsOfAShelf(): void
    {
        $books = array_map($this->book(...), [
            '/Overlord/Overlord 01.epub',
            '/Overlord/Part 10/Volume 1.epub',
            '/Overlord/Part 2/Volume 1.epub',
            '/Overlord/Part 2/Volume 2.epub',
            '/Overlord/Part 2/Side stories/Extra.epub',
            '/Overlord/Overlord 02.epub',
            '/Overlord/extras/Art book.epub',
            // Not below the shelf folder: its file moved, or its folder has another letter case
            '/overlord/Lost.epub',
        ]);

        $groups = (new BookFolderGrouper())->group($books, '/Overlord', 'Overlord');

        $this->assertSame([
            ['name' => 'Overlord', 'folder' => '/Overlord', 'books' => ['/Overlord/Overlord 01.epub', '/Overlord/Overlord 02.epub', '/overlord/Lost.epub']],
            ['name' => 'extras', 'folder' => '/Overlord/extras', 'books' => ['/Overlord/extras/Art book.epub']],
            ['name' => 'Part 2', 'folder' => '/Overlord/Part 2', 'books' => ['/Overlord/Part 2/Volume 1.epub', '/Overlord/Part 2/Volume 2.epub', '/Overlord/Part 2/Side stories/Extra.epub']],
            ['name' => 'Part 10', 'folder' => '/Overlord/Part 10', 'books' => ['/Overlord/Part 10/Volume 1.epub']],
        ], self::paths($groups));
        $this->assertSame($books[0], $groups[0]['books'][0], 'The groups hold the books themselves');
    }

    public function testAShelfWithoutBooksInItsOwnFolderHasNoEmptyFirstGroup(): void
    {
        $books = array_map($this->book(...), ['/Saga/Part 1/Vol 1.epub', '/Saga/Part 1/Vol 2.epub']);

        $groups = (new BookFolderGrouper())->group($books, '/Saga', 'Saga');

        $this->assertSame([
            ['name' => 'Part 1', 'folder' => '/Saga/Part 1', 'books' => ['/Saga/Part 1/Vol 1.epub', '/Saga/Part 1/Vol 2.epub']],
        ], self::paths($groups));
    }

    public function testATrailingSlashOfTheShelfPathIsIgnored(): void
    {
        $books = array_map($this->book(...), ['/Saga/Vol 1.epub', '/Saga/Part 1/Vol 2.epub']);

        $groups = (new BookFolderGrouper())->group($books, '/Saga/', 'Saga');

        $this->assertSame([
            ['name' => 'Saga', 'folder' => '/Saga', 'books' => ['/Saga/Vol 1.epub']],
            ['name' => 'Part 1', 'folder' => '/Saga/Part 1', 'books' => ['/Saga/Part 1/Vol 2.epub']],
        ], self::paths($groups));
    }

    public function testAFolderWhoseNameStartsLikeTheShelfIsNotInIt(): void
    {
        $books = array_map($this->book(...), ['/Saga 2/Vol 1.epub', '/Saga/Vol 1.epub']);

        $groups = (new BookFolderGrouper())->group($books, '/Saga', 'Saga');

        $this->assertSame([
            ['name' => 'Saga', 'folder' => '/Saga', 'books' => ['/Saga 2/Vol 1.epub', '/Saga/Vol 1.epub']],
        ], self::paths($groups), '"/Saga 2" is outside "/Saga": its book goes to the first group');
    }

    public function testNoBooksGiveNoGroups(): void
    {
        $this->assertSame([], (new BookFolderGrouper())->group([], '/Saga', 'Saga'));
        $this->assertSame([], (new BookFolderGrouper())->group([], '/', null));
    }

    public function testTheGroupsOfTheLibraryRoot(): void
    {
        $books = array_map($this->book(...), [
            '/Alone.epub',
            '/Overlord/Part 2/Volume 1.epub',
            '/Volume 10/Book.epub',
            '/Volume 9/Book.epub',
            '/Another alone.epub',
            '/Overlord/Overlord 01.epub',
        ]);

        $groups = (new BookFolderGrouper())->group(new \ArrayIterator($books), '/', null);

        $this->assertSame([
            ['name' => null, 'folder' => '/', 'books' => ['/Alone.epub', '/Another alone.epub']],
            ['name' => 'Overlord', 'folder' => '/Overlord', 'books' => ['/Overlord/Part 2/Volume 1.epub', '/Overlord/Overlord 01.epub']],
            ['name' => 'Volume 9', 'folder' => '/Volume 9', 'books' => ['/Volume 9/Book.epub']],
            ['name' => 'Volume 10', 'folder' => '/Volume 10', 'books' => ['/Volume 10/Book.epub']],
        ], self::paths($groups));
    }

    public function testTheLibraryRootWithoutBooksAtTheRoot(): void
    {
        $groups = (new BookFolderGrouper())->group([$this->book('/Saga/Vol 1.epub')], '/', null);

        $this->assertSame([
            ['name' => 'Saga', 'folder' => '/Saga', 'books' => ['/Saga/Vol 1.epub']],
        ], self::paths($groups));
    }
}
