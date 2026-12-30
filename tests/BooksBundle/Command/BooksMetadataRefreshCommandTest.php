<?php

namespace App\Tests\BooksBundle\Command;

use App\BooksBundle\Command\BooksMetadataRefreshCommand;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * books:metadata:refresh run with CommandTester on real files of a temporary library (real BookMetadataUpdater), the
 * repository, the entity manager and the publisher being stubs that record their calls:
 * - --dry-run prints the differences and writes nothing: no entity change, no flush, no Mercure update;
 * - a file that cannot be read is listed and the other books are still processed; the exit code is FAILURE as soon
 *   as one book failed;
 * - only the books that changed are flushed and published ("book:recreate"), in batches of 50, and the worker is asked
 *   for their covers once, at the end;
 * - --book limits the run to one book, and fails for an unknown id.
 */
class BooksMetadataRefreshCommandTest extends TestCase
{
    private EpubFixture $fixture;
    private Library $library;

    /** @var array<int, Book> */
    private array $books = [];

    private int $flushes = 0;

    /** @var list<array{int, string}> book id and action of every published update */
    private array $published = [];

    /** @var list<list<Book>> the books of each time the covers were asked for */
    private array $covers = [];

    /** @var list<string> repository methods called */
    private array $lookups = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->getDir());
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function tester(): CommandTester
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('find')->willReturnCallback(function (mixed $id): ?Book {
            $this->lookups[] = 'find';

            return $this->books[$id] ?? null;
        });
        $repository->method('findBy')->willReturnCallback(function (array $criteria, ?array $orderBy = null): array {
            $this->lookups[] = 'findBy';
            $this->assertSame([], $criteria);
            $this->assertSame(['id' => 'ASC'], $orderBy);

            return array_values($this->books);
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('publish')->willReturnCallback(function (Book $book, string $action): void {
            $this->published[] = [$book->getId(), $action];
        });
        $updater = new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $this->createStub(CacheManager::class));

        $covers = $this->createStub(CoverWarmup::class);
        $covers->method('start')->willReturnCallback(function (Book ...$books): void {
            $this->covers[] = $books;
        });

        return new CommandTester(new BooksMetadataRefreshCommand($repository, $updater, $publisher, $covers, $entityManager));
    }

    /**
     * The output on one line: SymfonyStyle wraps its blocks (and prefixes the lines of a note with "!").
     */
    private static function display(CommandTester $tester): string
    {
        return trim((string) preg_replace('/[\s!]+/u', ' ', $tester->getDisplay()));
    }

    private function addBook(int $id, string $url): Book
    {
        $book = (new Book())->setUrl($url)->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);

        return $this->books[$id] = $book;
    }

    private function writeEpub(string $name, string $title): void
    {
        $this->fixture->create(EpubFixture::opf(sprintf('<dc:title>%s</dc:title><dc:creator>Aki Author</dc:creator>', $title)), name: $name);
    }

    /**
     * Books 1 and 3 have a good file, book 2 a file that is not an EPUB.
     */
    private function addTwoGoodBooksAndABadOne(): void
    {
        $this->writeEpub('First.epub', 'First Title');
        $this->fixture->createFile('Broken.epub', 'This is plain text, not a zip archive.');
        $this->writeEpub('Saga/Third.epub', 'Third Title');
        $this->addBook(1, '/First.epub');
        $this->addBook(2, '/Broken.epub');
        $this->addBook(3, '/Saga/Third.epub');
    }

    public function testDryRunWritesNothing(): void
    {
        $this->writeEpub('First.epub', 'First Title');
        $this->writeEpub('Saga/Third.epub', 'Third Title');
        $this->addBook(1, '/First.epub');
        $this->addBook(3, '/Saga/Third.epub');
        $tester = $this->tester();

        $exitCode = $tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
        $this->assertSame([], $this->covers);
        $this->assertNull($this->books[1]->getBookMetadata(), 'The entity is untouched');
        $this->assertNull($this->books[3]->getBookMetadata());
        $display = self::display($tester);
        $this->assertStringContainsString('#1 /First.epub', $display);
        $this->assertStringContainsString('First Title', $display);
        $this->assertStringContainsString('#3 /Saga/Third.epub', $display);
        $this->assertStringContainsString('Third Title', $display);
        $this->assertStringContainsString('2 book(s) read, 2 would change (dry run: nothing written), 0 unchanged, 0 error(s).', $display);
    }

    public function testDryRunStillReportsABadFile(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
        $this->assertNull($this->books[1]->getBookMetadata());
        $this->assertNull($this->books[3]->getBookMetadata());
        $display = self::display($tester);
        $this->assertStringContainsString('/Broken.epub', $display);
        $this->assertStringContainsString('#3 /Saga/Third.epub', $display, 'The book after the bad one is still read');
        $this->assertStringContainsString('3 book(s) read, 2 would change (dry run: nothing written), 0 unchanged, 1 error(s).', $display);
    }

    public function testABadFileIsReportedAndTheOthersAreProcessed(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode, 'One error is a failure');
        $this->assertSame('First Title', $this->books[1]->getBookMetadata()?->getTitle());
        $this->assertNull($this->books[2]->getBookMetadata()?->getTitle());
        $this->assertSame('Third Title', $this->books[3]->getBookMetadata()?->getTitle(), 'The book after the bad one is still processed');
        $this->assertSame(1, $this->flushes);
        $this->assertSame([[1, BookUpdatePublisher::RECREATE], [3, BookUpdatePublisher::RECREATE]], $this->published);
        $display = self::display($tester);
        $this->assertStringContainsString('1 book(s) could not be read', $display);
        $this->assertStringContainsString('/Broken.epub', $display);
        $this->assertStringContainsString('not a readable zip archive', $display);
        $this->assertStringContainsString('3 book(s) read, 2 changed, 0 unchanged, 1 error(s).', $display);
        $this->assertSame(['findBy'], $this->lookups);
    }

    public function testAMissingFileIsAnErrorToo(): void
    {
        $this->addBook(1, '/Gone.epub');
        $this->addBook(2, '/../outside.epub');
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame(0, $this->flushes, 'Nothing changed: nothing to write');
        $this->assertSame([], $this->published);
        $this->assertStringContainsString('2 book(s) read, 0 changed, 0 unchanged, 2 error(s).', self::display($tester));
    }

    public function testUnchangedBooksAreNeitherWrittenNorPublished(): void
    {
        $this->writeEpub('First.epub', 'First Title');
        $this->writeEpub('Second.epub', 'Second Title');
        $this->addBook(1, '/First.epub');
        $this->addBook(2, '/Second.epub');
        $this->tester()->execute([]);
        $this->flushes = 0;
        $this->published = [];

        // Only the second file changes
        $this->writeEpub('Second.epub', 'Second Title, Revised');
        $tester = $this->tester();
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(1, $this->flushes);
        $this->assertSame([[2, BookUpdatePublisher::RECREATE]], $this->published);
        $display = self::display($tester);
        $this->assertStringNotContainsString('#1 /First.epub', $display);
        $this->assertStringContainsString('#2 /Second.epub', $display);
        $this->assertStringContainsString('Second Title, Revised', $display);
        $this->assertStringContainsString('2 book(s) read, 1 changed, 1 unchanged, 0 error(s).', $display);

        // And nothing at all the third time
        $this->flushes = 0;
        $this->published = [];
        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
        $this->assertStringContainsString('2 book(s) read, 0 changed, 2 unchanged, 0 error(s).', self::display($tester));
    }

    public function testOnlyTheBookAskedFor(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--book' => '3']);

        $this->assertSame(Command::SUCCESS, $exitCode, 'The bad file of another book does not matter');
        $this->assertSame(['find'], $this->lookups);
        $this->assertNull($this->books[1]->getBookMetadata());
        $this->assertSame('Third Title', $this->books[3]->getBookMetadata()?->getTitle());
        $this->assertSame(1, $this->flushes);
        $this->assertSame([[3, BookUpdatePublisher::RECREATE]], $this->published);
        $this->assertStringContainsString('1 book(s) read, 1 changed, 0 unchanged, 0 error(s).', self::display($tester));
    }

    public function testAnUnknownBookIsAFailure(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--book' => '99']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Book 99 not found.', self::display($tester));
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->published);
        $this->assertNull($this->books[1]->getBookMetadata());
    }

    public function testChangesAreFlushedInBatches(): void
    {
        // 120 books on the same file: batches of 50, 50 and 20
        $this->writeEpub('Shared.epub', 'Shared Title');
        for ($id = 1; $id <= 120; ++$id) {
            $this->addBook($id, '/Shared.epub');
        }
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(3, $this->flushes);
        $this->assertSame(range(1, 120), array_column($this->published, 0), 'Every changed book is published once');
        $this->assertSame([array_values($this->books)], $this->covers, 'Once for all of them');
        $this->assertStringContainsString('120 book(s) read, 120 changed, 0 unchanged, 0 error(s).', self::display($tester));
    }

    public function testLongValuesAreShortenedInTheTable(): void
    {
        $this->writeEpub('First.epub', str_repeat('Long ', 40));
        $this->addBook(1, '/First.epub');
        $tester = $this->tester();

        $tester->execute(['--dry-run' => true]);

        $this->assertStringContainsString('…', self::display($tester));
        $this->assertStringNotContainsString(str_repeat('Long ', 15), self::display($tester));
    }
}
