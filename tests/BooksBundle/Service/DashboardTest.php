<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\Dashboard;
use App\BooksBundle\Service\NextBookFinder;
use App\CoreBundle\Entity\User;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;

/**
 * The rows of the home page, with the queries played on objects in memory; DashboardQueriesTest reads the queries, and
 * NextBookFinderTest covers which volume is the next one.
 */
class DashboardTest extends TestCase
{
    /** @var array<int, Library> by id */
    private array $libraries = [];

    /** @var array<string, Shelf> by path */
    private array $shelves = [];

    /** @var array<string, Book> by path */
    private array $books = [];

    /** @var array<int, array<int, array{float, ?\DateTime}>> by the id of the user, then of the book */
    private array $progress = [];

    private int $queries = 0;

    public function testTheBookOfEachSeries(): void
    {
        $this->shelf('/Halfway', 3);
        $this->shelf('/Finished', 3);
        $this->shelf('/Nothing left', 2);
        $this->shelf('/Skipped', 4, 2);
        $this->shelf('/Never opened', 2);
        $this->read(1, '/Halfway/Vol 1.epub', 1, '2026-12-01');
        $this->read(1, '/Halfway/Vol 2.epub', 0.4, '2026-12-10');
        $this->read(1, '/Finished/Vol 1.epub', 1, '2026-12-20');
        // Marked as read without being opened: finished, and without a date
        $this->read(1, '/Finished/Vol 2.epub', 1, null);
        $this->read(1, '/Nothing left/Vol 1.epub', 1, '2026-12-21');
        $this->read(1, '/Nothing left/Vol 2.epub', 1, '2026-12-22');
        $this->read(1, '/Skipped/Vol 2.epub', 0.5, '2026-12-02');
        $this->read(1, '/Skipped/Vol 4.epub', 1, '2026-12-03');

        $items = $this->dashboard()->get(self::user(1))['continue'];

        $this->assertSame([
            ['/Finished/Vol 3.epub', 0],
            ['/Halfway/Vol 2.epub', 0.4],
            ['/Skipped/Vol 2.epub', 0.5],
        ], $this->places($items), 'The next one after the finished ones; the one left halfway when no volume follows');
        $this->assertEquals([
            'id' => $this->books['/Finished/Vol 3.epub']->getId(),
            'library_id' => 1,
            'shelf_id' => $this->shelves['/Finished']->getId(),
            'title' => 'Finished, Vol. 3',
            'creator' => 'Author',
            'series' => null,
            'cover_url' => '/cover/' . $this->books['/Finished/Vol 3.epub']->getId() . '?v=abc',
            'fraction' => 0,
            'last_read' => new \DateTime('2026-12-20'),
        ], $items[0], 'It takes the place of the volume that was read');
    }

    public function testTheBooksInNoShelf(): void
    {
        foreach (['/Saga/Saga - Vol 1.epub', '/Saga/Saga Volume 2.epub', '/Saga/Saga - Vol 3.epub', '/Alone 1.epub', '/Alone 2.epub'] as $url) {
            $this->book($url, 1);
        }
        $this->book('/Saga/Vol 1.epub', 2);
        $this->read(1, '/Saga/Saga - Vol 1.epub', 0.1, '2026-12-01');
        $this->read(1, '/Saga/Saga Volume 2.epub', 1, '2026-12-02');
        $this->read(1, '/Saga/Vol 1.epub', 0.2, '2026-12-03');
        $this->read(1, '/Alone 1.epub', 0.3, '2026-12-04');
        $this->read(1, '/Alone 2.epub', 0.4, '2026-12-05');

        $this->assertSame([
            ['/Alone 2.epub', 0.4],
            ['/Alone 1.epub', 0.3],
            ['/Saga/Vol 1.epub', 0.2],
            ['/Saga/Saga - Vol 3.epub', 0],
        ], $this->places($this->dashboard()->get(self::user(1))['continue']), 'One for each folder of each library, and each book right in a library');
    }

    public function testNeitherOfTwoUsersSeesTheProgressOfTheOther(): void
    {
        $this->shelf('/Shared', 4);
        $this->shelf('/Mine', 2);
        $this->shelf('/Theirs', 2);
        $this->read(1, '/Shared/Vol 1.epub', 1, '2026-12-01');
        $this->read(1, '/Mine/Vol 1.epub', 0.5, '2026-12-02');
        $this->read(2, '/Shared/Vol 1.epub', 1, '2026-12-03');
        $this->read(2, '/Shared/Vol 2.epub', 1, '2026-12-04');
        $this->read(2, '/Shared/Vol 3.epub', 0.7, '2026-12-05');
        $this->read(2, '/Theirs/Vol 1.epub', 1, '2026-12-01');
        // Finished by the other user only
        $this->read(2, '/Mine/Vol 1.epub', 1, null);

        $dashboard = $this->dashboard();

        $this->assertSame([['/Mine/Vol 1.epub', 0.5], ['/Shared/Vol 2.epub', 0]], $this->places($dashboard->get(self::user(1))['continue']));
        $this->assertSame([['/Shared/Vol 3.epub', 0.7], ['/Theirs/Vol 2.epub', 0]], $this->places($dashboard->get(self::user(2))['continue']));
        $this->assertSame([], $dashboard->get(self::user(3))['continue']);
    }

    /**
     * After "Saga EX", which has no number, "Saga old" comes by file name. It is another volume 1, before volume 2.
     */
    public function testVolumesThatLeadBackToEachOther(): void
    {
        $this->shelf('/S', 0);
        foreach (['/S/Saga 1.epub' => 'Saga, Vol. 1', '/S/Saga 2.epub' => 'Saga, Vol. 2', '/S/Saga EX.epub' => 'Saga EX', '/S/Saga old.epub' => 'Saga, Vol. 1', '/S/Another.epub' => 'Another'] as $url => $title) {
            $this->book($url, 1)->setShelf($this->shelves['/S'])->getBookMetadata()->setTitle($title);
            if ($title !== 'Another') {
                $this->read(1, $url, 1, '2026-12-01');
            }
        }

        $this->assertSame([], $this->dashboard()->get(self::user(1))['continue']);
    }

    public function testTheLastBooksOfEachLibrary(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->book("/Old $i.epub", 1, sprintf('2026-01-%02d', $i));
        }
        $this->book('/New.epub', 3, '2026-12-20')->getBookMetadata()->setCoverEntry(null, null);
        $this->library(2);

        $libraries = $this->dashboard()->get(self::user(1))['libraries'];

        $this->assertSame([[3, 'Library 3'], [1, 'Library 1']], array_map(static fn (array $library): array => [$library['id'], $library['name']], $libraries), 'The one with the newest book first, without the empty one');
        $this->assertCount(20, $libraries[1]['items']);
        $this->assertSame($this->books['/Old 25.epub']->getId(), $libraries[1]['items'][0]['id']);
        $this->assertNull($libraries[0]['items'][0]['cover_url']);
        $this->assertNull($libraries[0]['items'][0]['shelf_id']);
        $this->assertEquals(new \DateTimeImmutable('2026-12-20'), $libraries[0]['items'][0]['created']);
    }

    public function testTheQueriesDoNotGrowWithTheSeries(): void
    {
        $counts = [];
        foreach ([1, 25] as $count) {
            for ($i = 0; $i < $count; ++$i) {
                $this->shelf("/Series $count-$i", 3);
                $this->read(1, "/Series $count-$i/Vol 1.epub", 1, "2026-12-01 10:$i");
            }
            $this->queries = 0;
            $items = $this->dashboard()->get(self::user(1))['continue'];
            $counts[] = $this->queries;
        }

        $this->assertCount(20, $items);
        $this->assertSame([5, 5], $counts);
    }

    private static function user(int $id): User
    {
        $user = new User();
        self::set($user, 'id', $id);

        return $user;
    }

    private static function set(object $entity, string $property, mixed $value): void
    {
        new \ReflectionProperty($entity, $property)->setValue($entity, $value);
    }

    private function library(int $id): Library
    {
        if (!isset($this->libraries[$id])) {
            $this->libraries[$id] = new Library()->setName("Library $id");
            self::set($this->libraries[$id], 'id', $id);
        }

        return $this->libraries[$id];
    }

    /**
     * A shelf of library 1 with its volumes: "Vol 1.epub", "Vol 2.epub"…
     */
    private function shelf(string $path, int $volumes, int $first = 1): void
    {
        $shelf = $this->shelves[$path] = new Shelf()->setName($name = ltrim($path, '/'))->setPath($path)->setLibrary($this->library(1));
        self::set($shelf, 'id', count($this->shelves));
        for ($number = $first; $number <= $volumes; ++$number) {
            $this->book("$path/Vol $number.epub", 1)->setShelf($shelf)->getBookMetadata()->setTitle("$name, Vol. $number");
        }
    }

    private function book(string $url, int $library, string $created = '2026-01-01'): Book
    {
        $book = new Book()
            ->setUrl($url)
            ->setLibrary($this->library($library))
            ->setBookMetadata(new BookMetadata()->setTitle(basename($url, '.epub'))->setCreator('Author')->setCoverEntry('cover.jpg', 'abc'));
        self::set($book, 'id', count($this->books) + 100);
        self::set($book, 'created', new \DateTimeImmutable($created));

        return $this->books[$url] = $book;
    }

    private function read(int $user, string $url, float $fraction, ?string $when): void
    {
        $this->progress[$user][$this->books[$url]->getId()] = [$fraction, $when === null ? null : new \DateTime($when)];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array{string, float|int}> path and fraction
     */
    private function places(array $items): array
    {
        $paths = [];
        foreach ($this->books as $url => $book) {
            $paths[$book->getId()] = $url;
        }

        return array_map(static fn (array $item): array => [$paths[$item['id']], $item['fraction']], $items);
    }

    private function dashboard(): Dashboard
    {
        $counted = fn (\Closure $answer): \Closure => function (mixed ...$arguments) use ($answer): array {
            ++$this->queries;

            return $answer(...$arguments);
        };
        $fraction = fn (User $user, Book $book): float => $this->progress[$user->getId()][$book->getId()][0] ?? 0.0;
        $byPath = $this->books;
        ksort($byPath);

        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('findAll')->willReturnCallback($counted(fn (): array => array_values($this->libraries)));

        $progress = $this->createStub(BookProgressRepository::class);
        $progress->method('findBegun')->willReturnCallback($counted(function (User $user) use ($fraction): array {
            $rows = [];
            foreach ($this->books as $url => $book) {
                if ($fraction($user, $book) > 0) {
                    $rows[] = ['id' => $book->getId(), 'url' => $url, 'shelf' => $book->getShelfId(), 'library' => $book->getLibraryId(), 'fraction' => $fraction($user, $book), 'lastRead' => $this->progress[$user->getId()][$book->getId()][1]];
                }
            }
            usort($rows, static fn (array $a, array $b): int => $b['lastRead'] <=> $a['lastRead']);

            return $rows;
        }));

        $books = $this->createStub(BookRepository::class);
        $books->method('findShelvesLeft')->willReturnCallback($counted(fn (User $user): array => array_values(array_unique(array_map(
            static fn (Book $book): int => $book->getShelfId(),
            array_filter($this->books, static fn (Book $book): bool => $book->getShelf() !== null && $fraction($user, $book) < 1),
        )))));
        $books->method('findTogether')->willReturnCallback($counted(static function (array $ids, array $shelves, array $libraries) use ($byPath): array {
            $found = [];
            foreach ($byPath as $book) {
                if (in_array($book->getId(), $ids, true) || in_array($book->getShelfId(), $shelves, true) || ($book->getShelf() === null && in_array($book->getLibraryId(), $libraries, true))) {
                    $found[$book->getId()] = $book;
                }
            }

            return $found;
        }));
        $books->method('findRecentlyAdded')->willReturnCallback($counted(function (Library $library, int $limit): array {
            $found = array_values(array_filter($this->books, static fn (Book $book): bool => $book->getLibrary() === $library));
            usort($found, static fn (Book $a, Book $b): int => $b->getCreated() <=> $a->getCreated());

            return array_slice($found, 0, $limit);
        }));

        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturn(true);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path): string => "/cover/$path");

        return new Dashboard($libraries, $books, $progress, new NextBookFinder($books, new BookFolderGrouper()), new BookCoverUrlGenerator($cacheManager));
    }
}
