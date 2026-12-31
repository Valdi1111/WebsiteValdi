<?php

namespace App\Tests\BooksBundle\Command;

use App\BooksBundle\Command\BooksMetadataRefreshCommand;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\BooksBundle\Service\MetadataRefresher;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * books:metadata:refresh --dry-run on real files of a temporary library (real BookMetadataUpdater):
 * - it prints the differences and changes no entity;
 * - a file that cannot be read is listed and the other books are still read; the exit code is FAILURE as soon as one
 *   book failed;
 * - --book limits it to one book, and fails for an unknown id.
 *
 * MetadataRefresherTest has the refresh that the worker does.
 */
class BooksMetadataRefreshCommandTest extends TestCase
{
    private EpubFixture $fixture;
    private Library $library;

    /** @var array<int, Book> */
    private array $books = [];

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
        $updater = new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $this->createStub(CacheManager::class));

        return new CommandTester(new BooksMetadataRefreshCommand($this->createStub(LibraryRepository::class), $repository, $this->createStub(MetadataRefresher::class), $updater));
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
        $this->assertNull($this->books[1]->getBookMetadata(), 'The entity is untouched');
        $this->assertNull($this->books[3]->getBookMetadata());
        $display = self::display($tester);
        $this->assertStringContainsString('#1 /First.epub', $display);
        $this->assertStringContainsString('First Title', $display);
        $this->assertStringContainsString('#3 /Saga/Third.epub', $display);
        $this->assertStringContainsString('Third Title', $display);
        $this->assertStringContainsString('2 book(s) read, 2 would change (nothing is written), 0 unchanged, 0 error(s).', $display);
    }

    public function testDryRunStillReportsABadFile(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--dry-run' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertNull($this->books[1]->getBookMetadata());
        $this->assertNull($this->books[3]->getBookMetadata());
        $display = self::display($tester);
        $this->assertStringContainsString('/Broken.epub', $display);
        $this->assertStringContainsString('#3 /Saga/Third.epub', $display, 'The book after the bad one is still read');
        $this->assertStringContainsString('3 book(s) read, 2 would change (nothing is written), 0 unchanged, 1 error(s).', $display);
    }

    public function testOnlyTheBookAskedFor(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--dry-run' => true, '--book' => '3']);

        $this->assertSame(Command::SUCCESS, $exitCode, 'The bad file of another book does not matter');
        $this->assertSame(['find'], $this->lookups);
        $this->assertStringContainsString('1 book(s) read, 1 would change (nothing is written), 0 unchanged, 0 error(s).', self::display($tester));
    }

    public function testAnUnknownBookIsAFailure(): void
    {
        $this->addTwoGoodBooksAndABadOne();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--dry-run' => true, '--book' => '99']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Book 99 not found.', self::display($tester));
        $this->assertNull($this->books[1]->getBookMetadata());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unclearInputs(): iterable
    {
        yield 'nothing' => [[]];
        yield 'a book without --dry-run' => [['--book' => '3']];
        yield 'both' => [['library' => '3', '--dry-run' => true]];
        yield 'a book of the refresh that is queued' => [['library' => '3', '--book' => '3']];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('unclearInputs')]
    public function testItSaysWhatToGive(array $input): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::INVALID, $tester->execute($input));
        $this->assertStringContainsString('Give the id of a library', self::display($tester));
        $this->assertSame([], $this->lookups);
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
