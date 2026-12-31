<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Command\BooksAddCommand;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookAdder;
use App\BooksBundle\Service\BookAddProgress;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\UserRepository;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * "Add books" from the request to its end: the paths that are refused at once, what each new book gets (its metadata, its
 * shelf, the progress of the user who asked), and why a file cannot be added. MetadataRefresherTest has what the two
 * operations have in common.
 */
class BookAdderTest extends TestCase
{
    use BookWorkTestTrait {
        setUp as private setUpLibrary;
    }

    private BookAddProgress $progress;

    /** @var array<int, User> by id */
    private array $users = [];

    /** The shelf that MySQL finds for any folder */
    private ?Shelf $shelf = null;

    /** @var list<array<string, mixed>> criteria of ShelfRepository::findOneBy() */
    private array $shelfLookups = [];

    private bool $libraryIsDeleted = false;

    protected function setUp(): void
    {
        $this->setUpLibrary();
        $this->progress = new BookAddProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        foreach ([1, 2] as $id) {
            $this->users[$id] = new User();
            self::setId($this->users[$id], $id);
        }
    }

    public function testABookGetsTheMetadataOfItsFile(): void
    {
        $this->writeEpub('Saga/Vol 2.epub');
        $this->shelf = $this->shelf(5, '/Saga');

        $answer = $this->adder()->start($this->library, ['/Saga/Vol 2.epub'], $this->users[1]);

        $this->assertSame(['queued', 1, 0], self::state($answer));
        $this->assertArrayNotHasKey('work', $answer);
        $this->assertSame(['books:add 3'], $this->queued);

        $run = $this->adder()->run($this->library);

        $this->assertSame(['completed', 1, 1], self::state($run));
        $this->assertSame([], $run['errors']);
        [$book] = $this->saved;
        $this->assertSame('/Saga/Vol 2.epub', $book->getUrl());
        $this->assertSame([$this->library, $this->shelf], [$book->getLibrary(), $book->getShelf()]);

        $metadata = $book->getBookMetadata();
        $this->assertInstanceOf(BookMetadata::class, $metadata);
        $this->assertSame($book, $metadata->getBook());
        $this->assertSame('urn:uuid:1234', $metadata->getIdentifier());
        $this->assertSame('The Main Title', $metadata->getTitle());
        $this->assertSame('Aki Author', $metadata->getCreator());
        $this->assertSame(['Aki Author', 'Ito Illustrator'], array_column($metadata->getCreators() ?? [], 'name'));
        $this->assertSame('en', $metadata->getLanguage());
        $this->assertSame('2019-02-21', $metadata->getPublication()?->format('Y-m-d'));
        $this->assertSame('The Calibre Saga', $metadata->getSeries());
        $this->assertSame('2.00', $metadata->getSeriesIndex());
        $this->assertTrue($metadata->hasCover());
        $this->assertSame('OEBPS/Images/front.png', $metadata->getCoverPath());
        $this->assertSame(sprintf('%08x', crc32(EpubFixture::PNG)), $metadata->getCoverVersion());

        $this->assertSame([$this->users[1]], self::readers($book), 'The progress of the user who added it');
        $this->assertSame([['library' => $this->library, 'path' => '/Saga']], $this->shelfLookups, 'The shelf of the first folder, of this library');
        $this->assertSame([[5, BookUpdatePublisher::ADD]], $this->told);
        $this->assertSame([[$book]], $this->covers);
        $this->assertSame([], $this->removedImages, 'A new book has no thumbnails to remove');
    }

    public function testEachFileHasTheShelfOfItsFirstFolder(): void
    {
        foreach (['Alone.epub', 'Saga/Arc 1/Vol 2.epub', 'Cafe/Vol 1.epub', 'I see.. Dragon summoning.epub'] as $name) {
            $this->writeEpub($name);
        }
        // MySQL finds it for "/Cafe": the collation of the column ignores accents and letter case
        $this->shelf = $this->shelf(5, '/Café');

        $this->adder()->start($this->library, ['/Alone.epub', 'Saga//Arc 1/Vol 2.epub', '/Cafe/Vol 1.epub', '/I see.. Dragon summoning.epub'], $this->users[1]);
        $this->adder()->run($this->library);

        $this->assertSame(['/Alone.epub', '/Saga/Arc 1/Vol 2.epub', '/Cafe/Vol 1.epub', '/I see.. Dragon summoning.epub'], $this->savedPaths());
        $this->assertSame([null, null, null, null], array_map(static fn (Book $book): ?Shelf => $book->getShelf(), $this->saved));
        $this->assertSame(['/Saga', '/Cafe'], array_column($this->shelfLookups, 'path'));
    }

    public function testTwoAdminsAddAtTheSameTime(): void
    {
        $this->writeEpub('Vol 1.epub');
        $this->writeEpub('Vol 2.epub');
        $this->writeEpub('Vol 3.epub');

        $this->adder()->start($this->library, ['/Vol 1.epub', '/Vol 1.epub', '//Vol 1.epub'], $this->users[1]);
        $this->adder()->start($this->library, ['/Vol 2.epub', '/Vol 1.epub', '/Vol 3.epub'], $this->users[2]);
        $this->assertCount(1, $this->queued);
        $run = $this->adder()->run($this->library);

        $this->assertSame(['completed', 4, 4], self::state($run));
        $this->assertSame(['/Vol 1.epub', '/Vol 2.epub', '/Vol 3.epub'], $this->savedPaths());
        $this->assertSame([[$this->users[1]], [$this->users[2]], [$this->users[2]]], array_map(self::readers(...), $this->saved));
        $this->assertSame([['path' => '/Vol 1.epub', 'library_id' => null, 'shelf_id' => null, 'error' => 'This file is already in the library.']], $run['errors']);
    }

    public function testAUserDeletedMeanwhile(): void
    {
        $this->writeEpub('Vol 1.epub');
        $this->adder()->start($this->library, ['/Vol 1.epub'], $this->users[1]);
        unset($this->users[1]);

        $this->assertSame([], $this->adder()->run($this->library)['errors']);
        $this->assertSame([], self::readers($this->saved[0]));
    }

    public function testALibraryDeletedMeanwhile(): void
    {
        $this->writeEpub('Vol 1.epub');
        $this->adder()->start($this->library, ['/Vol 1.epub'], $this->users[1]);
        $this->libraryIsDeleted = true;

        $this->assertSame(['completed', 0, 0], self::state($this->adder()->run($this->library)));
        $this->assertSame([], $this->saved);
    }

    public function testAFileThatCannotBeAddedDoesNotStopTheOthers(): void
    {
        $this->fixture->createFile('library/Fake.epub', 'This is plain text, not a zip archive.');
        $this->fixture->create(EpubFixture::opf('<dc:title>No Container</dc:title>'), name: 'library/NoContainer.epub', container: false);
        $this->fixture->create('<package><metadata>', name: 'library/Broken.epub');
        $long = '/' . str_repeat('a', 150) . '/' . str_repeat('b', 150) . '.epub';
        $this->writeEpub($long);
        $this->writeEpub('Good.epub');

        $this->adder()->start($this->library, ['/Gone.epub', '/Fake.epub', '/NoContainer.epub', '/Broken.epub', $long, '/Good.epub'], $this->users[1]);
        $run = $this->adder()->run($this->library);

        $this->assertSame(['completed', 6, 6], self::state($run));
        $this->assertSame(['/Gone.epub', '/Fake.epub', '/NoContainer.epub', '/Broken.epub', $long], array_column($run['errors'], 'path'));
        $this->assertStringContainsString('not in the library any more', $run['errors'][0]['error']);
        foreach ([1, 2, 3] as $index) {
            $this->assertStringContainsString('not a readable EPUB', $run['errors'][$index]['error']);
        }
        $this->assertSame('The path is longer than 255 characters.', $run['errors'][4]['error']);
        $this->assertSame(['/Good.epub'], $this->savedPaths());
    }

    public function testALinkThatLeadsOutsideTheLibrary(): void
    {
        $this->writeEpub('../outside/Real.epub');
        if (!@symlink($this->fixture->path('outside/Real.epub'), $this->fixture->path('library/Linked.epub'))) {
            $this->markTestSkipped('Symbolic links are not supported here.');
        }

        $this->adder()->start($this->library, ['/Linked.epub'], $this->users[1]);

        $this->assertSame(['Access denied: the path points outside the library.'], array_column($this->adder()->run($this->library)['errors'], 'error'));
        $this->assertSame([], $this->saved);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traversals(): iterable
    {
        yield 'parent folder' => ['/../outside/Secret.epub'];
        yield 'parent folder in the middle' => ['/Saga/../../outside/Secret.epub'];
        yield 'relative parent folder' => ['../outside/Secret.epub'];
        yield 'backslashes' => ['..\\outside\\Secret.epub'];
        yield 'current folder' => ['/./Saga/Vol 2.epub'];
        yield 'NUL byte' => ["/Saga/Vol 2.epub\0.epub"];
    }

    #[DataProvider('traversals')]
    public function testAPathThatCouldLeaveTheLibraryIsRefusedAtOnce(string $path): void
    {
        try {
            $this->adder()->start($this->library, ['/Vol 1.epub', $path], $this->users[1]);
            $this->fail('It must be refused.');
        } catch (InvalidBookPathException) {
        }
        $this->assertSame([null, []], [$this->progress->of($this->library)->get(), $this->queued]);
    }

    public function testTheCommand(): void
    {
        $this->writeEpub('Vol 1.epub');
        $tester = new CommandTester(new BooksAddCommand($this->libraryRepository(), $this->adder()));

        $this->assertSame(Command::SUCCESS, $tester->execute(['library' => '3']));
        $this->assertStringContainsString('Nothing is queued', $tester->getDisplay());

        $this->adder()->start($this->library, ['/Vol 1.epub', '/Gone.epub'], $this->users[1]);
        $this->assertSame(Command::SUCCESS, $tester->execute(['library' => '3']));
        $this->assertStringContainsString('2 of 2 book(s) done, 1 error(s).', $tester->getDisplay());

        $this->assertSame(Command::FAILURE, $tester->execute(['library' => '4']));
        $this->assertStringContainsString('Library 4 not found.', $tester->getDisplay());
    }

    /**
     * @return list<?string>
     */
    private function savedPaths(): array
    {
        return array_map(static fn (Book $book): ?string => $book->getUrl(), $this->saved);
    }

    /**
     * @return list<?User>
     */
    private static function readers(Book $book): array
    {
        return array_values(array_map(static fn ($progress): ?User => $progress->getUser(), $book->getBookProgresses()->toArray()));
    }

    private function adder(): BookAdder
    {
        $books = $this->createStub(BookRepository::class);
        $books->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Book => array_find(
            $this->saved,
            static fn (Book $book): bool => $criteria === ['library' => $book->getLibrary(), 'url' => $book->getUrl()],
        ));
        $shelves = self::getStubBuilder(ShelfRepository::class)->disableOriginalConstructor()->onlyMethods(['findOneBy'])->getStub();
        $shelves->method('findOneBy')->willReturnCallback(function (array $criteria): ?Shelf {
            $this->shelfLookups[] = $criteria;

            return $this->shelf;
        });
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (int $id): ?User => $this->users[$id] ?? null);

        return new BookAdder($this->progress, new BookFileLocator(), $this->libraryRepository(), $books, $shelves, $users, $this->runner());
    }

    private function libraryRepository(): LibraryRepository
    {
        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('find')->willReturnCallback(fn (int $id): ?Library => $id === 3 && !$this->libraryIsDeleted ? $this->library : null);

        return $libraries;
    }
}
