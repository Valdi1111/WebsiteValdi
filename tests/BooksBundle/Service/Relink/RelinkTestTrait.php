<?php

namespace App\Tests\BooksBundle\Service\Relink;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\RelinkException;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookAddProgress;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\CoverWarmup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\BooksBundle\Service\MetadataRefresher;
use App\BooksBundle\Service\Relink\Relinker;
use App\CoreBundle\Entity\User;
use App\Tests\BooksBundle\Epub\EpubFixture;
use App\Tests\CoreBundle\Doctrine\MemoryDriver;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * A temporary library, and the tables of the books in memory behind the real unit of work of Doctrine, for a
 * KernelTestCase: it inserts, then updates, then deletes, and refuses to go on with a row whose parent it has deleted.
 * The queries of the repositories find what the unit of work has, the paths without letter case as MySQL does.
 */
trait RelinkTestTrait
{
    private EpubFixture $fixture;
    private MemoryDriver $driver;
    private EntityManager $entityManager;
    private Library $library;
    private BookAddProgress $adding;

    /** @var array<string, User> */
    private array $users = [];

    /** @var list<list<int>> the books whose metadata were asked for again */
    private array $refreshed = [];

    /** @var list<string> the books whose images were removed */
    private array $removedImages = [];

    /** How many times the open pages were told */
    private int $told = 0;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->driver = new MemoryDriver([
            'book_shelf' => [['library_id', 'path'], ['library_id', 'name']],
            'book_progress' => [['book_id', 'user_id']],
            'book_metadata' => [['book_id']],
            'book_edit_session' => [['book_id']],
        ], ['book' => ['book_id', ['book_metadata', 'book_progress', 'book_bookmark', 'book_note', 'book_edit_session']]]);
        $this->entityManager = new EntityManager(new Connection([], $this->driver), static::getContainer()->get('doctrine')->getManager()->getConfiguration());
        $this->adding = new BookAddProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()));
        $this->fixture->createFile('library/Another.epub', 'the disk is mounted');
        $this->entityManager->persist($this->library = new Library()->setName('Novels')->setBasePath($this->fixture->path('library')));
        foreach (['Ann', 'Bob'] as $name) {
            $this->entityManager->persist($this->users[$name] = new User()->setEmail("$name@example.org")->setPassword('x'));
        }
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    private function file(string $path): void
    {
        $this->fixture->createFile("library$path", $path);
    }

    private function shelf(string $name, string $path): Shelf
    {
        $shelf = new Shelf()->setName($name)->setPath($path);
        $this->library->addBook($shelf);
        $this->entityManager->persist($shelf);
        $this->entityManager->flush();

        return $shelf;
    }

    /**
     * @param array<string, float> $positions how far each user is, by name: the count of the pages stays at 0 for who only
     *                                         opened the book, and for who marked it as read
     */
    private function book(string $path, ?Shelf $shelf = null, array $positions = [], ?string $title = null, ?string $identifier = null): Book
    {
        $book = new Book()->setUrl($path)->setLibrary($this->library)->setShelf($shelf)
            ->setBookMetadata(new BookMetadata()->setTitle($title ?? $path)->setIdentifier($identifier));
        foreach ($positions as $name => $fraction) {
            $book->addBookProgress(new BookProgress()->setUser($this->users[$name])->setFraction($fraction)->setCurrent($fraction < 1 ? (int) ($fraction * 100) : 0)->setPosition($fraction > 0 ? "$path $fraction" : null));
        }
        $this->entityManager->persist($book);
        $this->entityManager->flush();

        return $book;
    }

    private function annotate(Book $book, string $name, string $cfi): void
    {
        $book->addBookBookmark(new BookBookmark()->setUser($this->users[$name])->setCfi($cfi));
        $book->addBookNote(new BookNote()->setUser($this->users[$name])->setCfi($cfi)->setText('A text'));
        $this->entityManager->flush();
    }

    /**
     * Opens the EPUB editor on a book, with or without a change that is not saved.
     */
    private function edit(Book $book, bool $changed): void
    {
        $entries = [['name' => 'a.xhtml', 'sha1' => sha1('before'), 'size' => 6]];
        $this->fixture->createFile("editor/{$book->getId()}/content/a.xhtml", $changed ? 'after' : 'before');
        $this->entityManager->persist(new BookEditSession($book, null)->setEntries($entries)->setDirty($changed));
        $this->entityManager->flush();
    }

    private function assertRefused(int $status, string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('It must be refused.');
        } catch (RelinkException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    /**
     * @return list<list<mixed>> the rows of a table, sorted
     */
    private function rows(string $table, string ...$columns): array
    {
        // Another flush, as the rest of the request can do
        $this->entityManager->flush();
        $rows = array_map(static fn (array $row): array => array_map(static fn (string $column): mixed => $row[$column], $columns), array_values($this->driver->rows[$table] ?? []));
        sort($rows);

        return $rows;
    }

    /**
     * What a query finds: the rows of the last flush.
     *
     * @template T of object
     *
     * @param class-string<T>   $class
     * @param callable(T): bool $matches
     *
     * @return list<T>
     */
    private function managed(string $class, callable $matches): array
    {
        return array_values(array_filter($this->entityManager->getUnitOfWork()->getIdentityMap()[$class] ?? [], $matches));
    }

    private function bookRepository(): BookRepository
    {
        $repository = self::getStubBuilder(BookRepository::class)->disableOriginalConstructor()->onlyMethods(['find', 'findBy', 'findByShelf', 'getWithPath', 'getRelinkKeys'])->getStub();
        $repository->method('find')->willReturnCallback(fn (int $id): ?Book => $this->managed(Book::class, static fn (Book $book): bool => $book->getId() === $id)[0] ?? null);
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => $this->managed(Book::class, static fn (Book $book): bool => $book->getLibrary() === $criteria['library'] && strcasecmp((string) $book->getUrl(), $criteria['url']) === 0));
        $repository->method('findByShelf')->willReturnCallback(fn (Shelf $shelf): array => $this->managed(Book::class, static fn (Book $book): bool => $book->getShelf() === $shelf));
        $repository->method('getWithPath')->willReturnCallback(fn (Library $library, string $path): array => $this->managed(Book::class, static fn (Book $book): bool => str_starts_with((string) $book->getUrl(), "$path/")));
        $repository->method('getRelinkKeys')->willReturnCallback(fn (): array => array_map(static fn (Book $book): array => [
            'id' => $book->getId(), 'url' => $book->getUrl(), 'title' => $book->getBookMetadata()?->getTitle(), 'identifier' => $book->getBookMetadata()?->getIdentifier(),
        ], $this->managed(Book::class, static fn (): bool => true)));

        return $repository;
    }

    private function shelfRepository(): ShelfRepository
    {
        $repository = self::getStubBuilder(ShelfRepository::class)->disableOriginalConstructor()->onlyMethods(['findOneBy'])->getStub();
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Shelf => $this->managed(Shelf::class, static fn (Shelf $shelf): bool => $shelf->getLibrary() === $criteria['library'] && strcasecmp((string) $shelf->getPath(), $criteria['path']) === 0)[0] ?? null);

        return $repository;
    }

    private function relinker(): Relinker
    {
        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findForBook')->willReturnCallback(fn (Book $book): ?BookEditSession => $this->managed(BookEditSession::class, static fn (BookEditSession $session): bool => $session->getBook() === $book)[0] ?? null);
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('library')->willReturnCallback(function (): void {
            ++$this->told;
        });
        $editor = new BookEditor(
            $this->entityManager,
            $sessions,
            new BookFileLocator(),
            new EpubWorkspace($this->fixture->path('editor')),
            $this->createStub(EpubPacker::class),
            new EpubPackageReader(),
            $this->createStub(EpubTreeBuilder::class),
            $this->createStub(BookMetadataUpdater::class),
            $publisher,
            $this->createStub(CoverWarmup::class),
            new LockFactory(new InMemoryStore()),
        );
        $refresher = $this->createStub(MetadataRefresher::class);
        $refresher->method('start')->willReturnCallback(function (Library $library, array $books, ?string $shelf): array {
            $this->refreshed[] = $books;

            return [];
        });
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (string $path): void {
            $this->removedImages[] = $path;
        });

        return new Relinker(new BookFileLocator(), $this->adding, $editor, $refresher, $publisher, $cacheManager, $this->entityManager);
    }
}
