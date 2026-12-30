<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Command\BooksMetadataRefreshCommand;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\MetadataRefresher;
use App\BooksBundle\Service\MetadataRefreshProgress;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * A refresh of the metadata from the button to its end: what is queued, what each book gets, what the pages are told, and
 * how a long one leaves the worker to the others.
 */
class MetadataRefresherTest extends TestCase
{
    use BookWorkTestTrait {
        setUp as private setUpLibrary;
    }

    private MetadataRefreshProgress $progress;

    /** @var array<int, Book> by id */
    private array $books = [];

    protected function setUp(): void
    {
        $this->setUpLibrary();
        $this->progress = new MetadataRefreshProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
    }

    public function testTheFilesAreReadAgain(): void
    {
        $this->writeEpub('Saga/Vol 1.epub', 'A New Title');
        $this->writeEpub('Vol 2.epub', 'Without metadata');
        $this->addBook(7, '/Saga/Vol 1.epub', $this->shelf(5, '/Saga'))
            ->setBookMetadata(new BookMetadata()->setTitle('An Old Title')->setCoverEntry('OEBPS/Images/front.png', sprintf('%08x', crc32(EpubFixture::PNG))));
        $this->addBook(8, '/Vol 2.epub');

        $answer = $this->refresher()->start($this->library, null, null);

        $this->assertSame(['queued', 2, 0], self::state($answer));
        $this->assertArrayNotHasKey('work', $answer);
        $this->assertSame(['books:metadata:refresh 3'], $this->queued);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 2, 2], self::state($run));
        $this->assertSame([], $run['errors']);
        $this->assertSame(['A New Title', 'Without metadata'], array_map(static fn (Book $book): ?string => $book->getBookMetadata()?->getTitle(), $this->saved));
        $this->assertSame(['7', '8'], $this->removedImages, 'Made again also when the cover did not change');
        $this->assertSame([[$this->books[7], $this->books[8]]], $this->covers, 'Once for all of them');
        $this->assertSame([[5, BookUpdatePublisher::RECREATE], [null, BookUpdatePublisher::RECREATE]], $this->told);
        $this->assertSame(['books:metadata:refresh 3', 'covers'], $this->queued);
    }

    public function testNothingToRefresh(): void
    {
        $this->assertSame(['completed', 0, 0], self::state($this->refresher()->start($this->library, [99], null)));
        $this->assertSame([], $this->queued);
        $this->assertNull($this->refresher()->run($this->library));
    }

    public function testWhatIsAddedWhileTheWorkerIsAtWork(): void
    {
        $this->writeEpub('Vol 1.epub');
        foreach ([7, 8, 9] as $id) {
            $this->addBook($id, '/Vol 1.epub');
        }
        $id = $this->refresher()->start($this->library, [7, 8], null)['id'];
        $this->meanwhile = fn (): array => $this->refresher()->start($this->library, [8, 9], null);

        $run = $this->refresher()->run($this->library);

        $this->assertSame([$id, ['completed', 3, 3]], [$run['id'] ?? null, self::state($run)]);
        $this->assertSame([7, 8, 9], array_map(static fn (Book $book): ?int => $book->getId(), $this->saved));
        $this->assertSame(['books:metadata:refresh 3', 'covers'], $this->queued);
    }

    public function testWhatIsAddedToARunThatWaits(): void
    {
        $this->writeEpub('Vol 1.epub');
        foreach ([7, 8, 9] as $id) {
            $this->addBook($id, '/Vol 1.epub');
        }

        $this->refresher()->start($this->library, [7, 8], null);
        $answer = $this->refresher()->start($this->library, [8, 9], null);

        $this->assertSame(['queued', 3, 0], self::state($answer), 'Book 8 is there already');
        $this->assertCount(1, $this->queued);
        $this->refresher()->run($this->library);
        $this->assertSame([7, 8, 9], array_map(static fn (Book $book): ?int => $book->getId(), $this->saved));

        $this->assertSame(['queued', 1, 0], self::state($this->refresher()->start($this->library, [8], null)), 'Another run');
    }

    public function testABookThatCannotBeReadDoesNotStopTheOthers(): void
    {
        $this->fixture->createFile('library/Fake.epub', 'This is plain text, not a zip archive.');
        $this->writeEpub('Good.epub');
        $this->addBook(5, '/Gone.epub', $this->shelf(6, '/Saga'));
        $this->addBook(6, '/Fake.epub');
        $this->addBook(7, '/../outside/Secret.epub');
        $this->addBook(8, '/Deleted.epub');
        $this->addBook(9, '/Good.epub');
        $this->refresher()->start($this->library, null, null);
        unset($this->books[8]);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 4, 4], self::state($run), 'The book deleted meanwhile is left out');
        $this->assertSame(['/Gone.epub', '/Fake.epub', '/../outside/Secret.epub'], array_column($run['errors'], 'path'));
        $this->assertSame([[3, 6], [3, null], [3, null]], array_map(static fn (array $error): array => [$error['library_id'], $error['shelf_id']], $run['errors']), 'The page of the shelf');
        $this->assertSame('The file is not in the library any more: it was moved, renamed or deleted.', $run['errors'][0]['error']);
        $this->assertStringStartsWith('The file is not a readable EPUB: ', $run['errors'][1]['error']);
        $this->assertSame('Invalid book path: directory traversal is forbidden.', $run['errors'][2]['error']);
        $this->assertSame([$this->books[5], $this->books[7], $this->books[9]], $this->saved, 'Two of them are missing now');
        $this->assertSame([5 => true, 6 => false, 7 => true, 9 => false], array_map(static fn (Book $book): bool => $book->isMissing(), $this->books));
        $this->assertNull($this->books[5]->getBookMetadata(), 'Not empty ones');
        $this->assertSame([[6, BookUpdatePublisher::RECREATE], [null, BookUpdatePublisher::RECREATE]], $this->told, 'The page of the shelf shows that a file is missing');
        $this->assertSame([[$this->books[9]]], $this->covers);
        $this->assertSame(['9'], $this->removedImages);
    }

    public function testALibraryWhoseDiskIsNotMounted(): void
    {
        // Its folder is there, and empty
        $this->addBook(7, '/Vol 1.epub')->setMissing(true);
        $this->addBook(8, '/Vol 2.epub');
        $this->refresher()->start($this->library, null, null);

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 2, 2], self::state($run));
        $this->assertSame(array_fill(0, 2, 'The folder of the library cannot be reached: its disk may not be mounted.'), array_column($run['errors'], 'error'));
        $this->assertSame([], $this->saved);
        $this->assertSame([true, false], [$this->books[7]->isMissing(), $this->books[8]->isMissing()], 'As before');
    }

    public function testAFileThatIsBack(): void
    {
        $this->writeEpub('Vol 1.epub');
        $this->addBook(7, '/Vol 1.epub')->setMissing(true);
        $this->refresher()->start($this->library, [7], null);

        $this->refresher()->run($this->library);

        $this->assertFalse($this->books[7]->isMissing());
        $this->assertSame([$this->books[7]], $this->saved);
    }

    public function testAnErrorOfTheDatabase(): void
    {
        $this->writeEpub('Vol 1.epub');
        $this->addBook(7, '/Vol 1.epub');
        $this->addBook(8, '/Vol 1.epub');
        $this->refresher()->start($this->library, null, null);
        $this->databaseError = new \RuntimeException('SQLSTATE[22001]: Data too long');

        $this->assertSame(['queued', 2, 1], self::state($this->refresher()->run($this->library)), 'Its manager is closed: the next message has a new one');
        $this->assertSame(['books:metadata:refresh 3', 'covers', 'books:metadata:refresh 3'], $this->queued);

        $this->managerIsOpen = true;
        $run = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 2, 2], self::state($run));
        $this->assertSame([['path' => '/Vol 1.epub', 'library_id' => 3, 'shelf_id' => null, 'error' => 'It could not be saved: the reason is in the log of the site.']], $run['errors']);
        $this->assertSame([$this->books[8]], $this->saved);
    }

    public function testALongRunGoesOnInAnotherOne(): void
    {
        $this->writeEpub('Vol 1.epub');
        $saga = $this->shelf(5, '/Saga');
        foreach (range(1, 70) as $id) {
            $this->addBook($id, '/Vol 1.epub', $id > 60 ? null : $saga);
        }
        $this->refresher()->start($this->library, null, null);
        $this->seconds = 1;

        $run = $this->refresher()->run($this->library);

        $this->assertSame(['queued', 70, 60], self::state($run));
        $this->assertSame(['books:metadata:refresh 3', 'covers', 'books:metadata:refresh 3'], $this->queued, 'The covers come before the next books');
        $this->assertCount(20, $this->told, 'Every 3 seconds, not for each book');

        $last = $this->refresher()->run($this->library);

        $this->assertSame(['completed', 70, 70], self::state($last));
        $this->assertSame($run['id'], $last['id'], 'The panel goes on with the same one');
        $this->assertSame([60, 10], array_map(count(...), $this->covers));
        $this->assertSame([null, BookUpdatePublisher::RECREATE], $this->told[array_key_last($this->told)]);
    }

    public function testTheCommand(): void
    {
        $this->writeEpub('Vol 1.epub');
        $this->addBook(7, '/Vol 1.epub');
        $this->addBook(8, '/Gone.epub');
        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('find')->willReturnCallback(fn (int $id): ?Library => $id === 3 ? $this->library : null);
        $tester = new CommandTester(new BooksMetadataRefreshCommand($libraries, $this->bookRepository(), $this->refresher(), $this->createStub(BookMetadataUpdater::class)));

        $this->assertSame(Command::SUCCESS, $tester->execute(['library' => '3']));
        $this->assertStringContainsString('Nothing is queued', $tester->getDisplay());

        $this->refresher()->start($this->library, null, null);
        $this->assertSame(Command::SUCCESS, $tester->execute(['library' => '3']));
        $this->assertStringContainsString('/Gone.epub', $tester->getDisplay());
        $this->assertStringContainsString('2 of 2 book(s) done, 1 error(s).', $tester->getDisplay());

        $this->assertSame(Command::FAILURE, $tester->execute(['library' => '4']));
        $this->assertStringContainsString('Library 4 not found.', $tester->getDisplay());
    }

    private function addBook(int $id, string $url, ?Shelf $shelf = null): Book
    {
        $book = new Book()->setUrl($url)->setLibrary($this->library)->setShelf($shelf);
        self::setId($book, $id);

        return $this->books[$id] = $book;
    }

    private function refresher(): MetadataRefresher
    {
        return new MetadataRefresher($this->progress, $this->bookRepository(), $this->runner());
    }

    private function bookRepository(): BookRepository
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('find')->willReturnCallback(fn (int $id): ?Book => $this->books[$id] ?? null);
        $repository->method('findIds')->willReturnCallback(fn (Library $library, ?array $ids): array => array_values(array_filter(array_keys($this->books), static fn (int $id): bool => $ids === null || in_array($id, $ids, true))));

        return $repository;
    }
}
