<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\ShelfConflictException;
use App\BooksBundle\Exception\ShelfFolderNotFoundException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\ShelfCreator;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The preview and the creation of a shelf (ShelfCreator) on a temporary library, with the real BookRepository over a
 * list of books that answers its LIKE as MySQL does with the collation of the column: letter case and accents ignored,
 * "%" and "_" as wildcards unless escaped.
 *
 * - The preview and the creation take the same books, whatever the folder is called: not the ones of a folder that
 *   starts with the same name, of a folder whose name the wildcards or the collation would match, of another library;
 *   the books of another shelf move, and the preview names the shelf they leave.
 * - The same refusals for both, and nothing saved then nor by a preview. The name and the folder of a shelf of another
 *   library are free.
 * - The .epub files not registered yet are counted in that folder only; links and folders that cannot be read do not
 *   break the preview.
 */
class ShelfCreatorTest extends TestCase
{
    private EpubFixture $fixture;
    private Library $library;
    private Library $otherLibrary;

    /** @var list<Book> the book table */
    private array $books = [];

    /** @var list<Shelf> the shelf table */
    private array $shelves = [];

    /** @var list<object> */
    private array $persisted = [];

    private int $flushes = 0;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        mkdir($this->fixture->path('library'));
        $this->library = $this->library(3, $this->fixture->path('library'));
        $this->otherLibrary = $this->library(4, $this->fixture->path('other'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function library(int $id, string $basePath): Library
    {
        $library = (new Library())->setName("Library $id")->setBasePath($basePath);
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, $id);

        return $library;
    }

    private function shelf(int $id, string $name, string $path, ?Library $library = null): Shelf
    {
        $shelf = (new Shelf())->setName($name)->setPath($path)->setLibrary($library ?? $this->library);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, $id);

        return $this->shelves[] = $shelf;
    }

    /**
     * A registered book, with its file on disk
     */
    private function book(string $url, ?Library $library = null, ?Shelf $shelf = null): Book
    {
        $library ??= $this->library;
        $this->fixture->createFile(($library === $this->library ? 'library' : 'other') . $url, 'book');
        $book = (new Book())->setUrl($url)->setLibrary($library)->setShelf($shelf);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 100 + count($this->books));

        return $this->books[] = $book;
    }

    /**
     * A file of the library that is not registered
     */
    private function file(string $path): string
    {
        return $this->fixture->createFile('library' . $path, 'file');
    }

    /**
     * Whether MySQL finds the two texts equal under utf8mb4_unicode_ci, as far as these tests need it.
     */
    private static function collate(string $text): string
    {
        return mb_strtolower(strtr($text, ['É' => 'E', 'é' => 'e']));
    }

    /**
     * SQL LIKE under that collation, with "\" as the escape character
     */
    private static function like(string $text, string $pattern): bool
    {
        $regex = preg_replace_callback(
            '/\\\\(.)|(.)/su',
            static fn (array $m): string => match (true) {
                isset($m[2]) && $m[2] === '%' => '.*',
                isset($m[2]) && $m[2] === '_' => '.',
                default => preg_quote($m[2] ?? $m[1], '/'),
            },
            self::collate($pattern),
        );

        return preg_match('/^' . $regex . '$/suD', self::collate($text)) === 1;
    }

    private function creator(): ShelfCreator
    {
        $queries = $this->createStub(EntityManagerInterface::class);
        $queries->method('getClassMetadata')->willReturn(new ClassMetadata(Book::class));
        $queries->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($queries));
        $queries->method('createQuery')->willReturnCallback(function (): Query {
            $parameters = [];
            $query = $this->createStub(Query::class);
            $query->method('setParameters')->willReturnCallback(static function (ArrayCollection $given) use ($query, &$parameters): Query {
                foreach ($given as $parameter) {
                    $parameters[$parameter->getName()] = $parameter->getValue();
                }

                return $query;
            });
            $query->method('setFirstResult')->willReturnSelf();
            $query->method('setMaxResults')->willReturnSelf();
            $query->method('getResult')->willReturnCallback(function () use (&$parameters): array {
                $found = array_values(array_filter($this->books, static fn (Book $book): bool => $book->getLibrary() === $parameters['library']
                    && self::like((string) $book->getUrl(), $parameters['path'])));
                usort($found, static fn (Book $a, Book $b): int => strcmp(self::collate((string) $a->getUrl()), self::collate((string) $b->getUrl())));

                return $found;
            });

            return $query;
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($queries);

        $shelves = $this->createStub(ShelfRepository::class);
        $shelves->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Shelf => array_find(
            $this->shelves,
            static fn (Shelf $shelf): bool => array_all($criteria, static fn (string|Library $value, string $field): bool => $value instanceof Library
                ? $field === 'library' && $shelf->getLibrary() === $value
                : self::collate($value) === self::collate((string) ($field === 'path' ? $shelf->getPath() : $shelf->getName()))),
        ));

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('isStored')->willReturn(true);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "/media/$filter/$path");

        return new ShelfCreator($entityManager, new BookFileLocator(), new BookRepository($registry), $shelves, new BookCoverUrlGenerator($cacheManager));
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame([], $this->persisted);
        $this->assertSame(0, $this->flushes);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function folders(): iterable
    {
        yield 'a folder another one starts with' => ['/Saga', ['/Saga/Part 2/Vol 1.epub', '/Saga/Vol 1.epub']];
        yield 'the longer one' => ['/Saga 2', ['/Saga 2/Vol 1.epub']];
        yield 'an underscore' => ['/A_c', ['/A_c/Vol 1.epub']];
        yield 'a percent sign' => ['/50% off', ['/50% off/Vol 1.epub']];
        yield 'capitals' => ['/Abc', ['/Abc/Vol 1.epub']];
        yield 'small letters' => ['/abc', ['/abc/Vol 1.epub']];
        yield 'an accent' => ['/Café', ['/Café/Vol 1.epub']];
        yield 'an empty folder' => ['/Empty', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('folders')]
    public function testThePreviewAndTheCreationTakeTheSameBooks(string $folder, array $expected): void
    {
        foreach ([
            '/Root.epub', '/Saga.epub', '/Saga/Vol 1.epub', '/Saga/Part 2/Vol 1.epub', '/Saga 2/Vol 1.epub', '/Other/Saga/Vol 1.epub',
            '/A_c/Vol 1.epub', '/Abc/Vol 1.epub', '/abc/Vol 1.epub',
            '/50% off/Vol 1.epub', '/50 euro off/Vol 1.epub', '/50 percent off/Vol 1.epub',
            '/Café/Vol 1.epub', '/Cafe/Vol 1.epub',
        ] as $url) {
            $this->book($url);
            // The same files in another library
            $this->book($url, $this->otherLibrary);
        }
        mkdir($this->fixture->path('library/Empty'));
        $creator = $this->creator();

        $preview = $creator->preview($this->library, $folder);
        $this->assertNothingSaved();
        $shelf = $creator->create($this->library, $folder, 'A name');

        $created = $shelf->getBooks()->toArray();
        $this->assertSame($expected, array_map(static fn (Book $book): ?string => $book->getUrl(), array_values($created)));
        $this->assertSame(array_map(static fn (Book $book): ?int => $book->getId(), array_values($created)), array_column($preview->books, 'id'));
        $this->assertSame($expected, array_column($preview->books, 'url'));
        $this->assertSame(0, $preview->unregisteredCount, 'Every file is registered');
        $this->assertSame([$shelf], $this->persisted);
        $this->assertSame(1, $this->flushes);
        foreach ($this->books as $book) {
            $this->assertSame(in_array($book, $created, true) ? $shelf : null, $book->getShelf());
        }
    }

    public function testWhatThePreviewSaysOfABook(): void
    {
        $deeper = $this->shelf(7, 'Old shelf', '/Overlord/Part 2');
        $this->book('/Overlord/Part 2/Vol 2.epub', shelf: $deeper);
        $this->book('/Overlord/Vol 1.epub')->setBookMetadata((new BookMetadata())->setTitle('Overlord 1')->setCover(true)->setCoverEntry('cover.jpg', 'abc'));
        $this->book('/Overlord/Vol 3.epub')->setBookMetadata((new BookMetadata())->setTitle('Overlord 3'));
        $creator = $this->creator();

        $preview = $creator->preview($this->library, 'Overlord//');

        $this->assertSame('/Overlord', $preview->path);
        $this->assertSame([
            ['id' => 100, 'title' => null, 'url' => '/Overlord/Part 2/Vol 2.epub', 'cover_url' => null, 'shelf' => ['id' => 7, 'name' => 'Old shelf']],
            ['id' => 101, 'title' => 'Overlord 1', 'url' => '/Overlord/Vol 1.epub', 'cover_url' => '/media/books_thumb/101?v=abc', 'shelf' => null],
            ['id' => 102, 'title' => 'Overlord 3', 'url' => '/Overlord/Vol 3.epub', 'cover_url' => null, 'shelf' => null],
        ], $preview->books);
        $this->assertSame($deeper, $this->books[0]->getShelf(), 'A preview moves nothing');

        $shelf = $creator->create($this->library, 'Overlord//', 'Overlord');

        $this->assertSame($shelf, $this->books[0]->getShelf(), 'The creation moves the book, as the preview said');
        $this->assertSame(3, $shelf->getBooksCount());
    }

    public function testTheSuggestedName(): void
    {
        mkdir($this->fixture->path('library/Overlord'));
        mkdir($this->fixture->path('library/Saga'));
        // Its folder has another name
        $this->shelf(5, 'saga', '/Something');
        $creator = $this->creator();

        $free = $creator->preview($this->library, '/Overlord');
        $this->assertSame(['Overlord', true], [$free->name, $free->nameAvailable]);

        $taken = $creator->preview($this->library, '/Saga');
        $this->assertSame(['Saga', false], [$taken->name, $taken->nameAvailable], 'The unique index ignores letter case too');
        $this->expectException(ShelfConflictException::class);
        $this->expectExceptionMessage('Another shelf already has this name.');
        $creator->create($this->library, '/Saga', ' Saga ');
    }

    public function testAnotherLibraryMayHaveTheSameShelf(): void
    {
        $this->book('/Saga/Vol 1.epub');
        $theirs = $this->shelf(5, 'Saga', '/Saga', $this->otherLibrary);
        $creator = $this->creator();

        $this->assertTrue($creator->preview($this->library, '/Saga')->nameAvailable);
        $shelf = $creator->create($this->library, '/Saga', 'Saga');

        $this->assertSame($this->library, $shelf->getLibrary());
        $this->assertSame([$shelf], $this->persisted);
        $creator->assertNameIsFree($this->otherLibrary, 'Saga', $theirs);
        $this->expectException(ShelfConflictException::class);
        $creator->assertNameIsFree($this->otherLibrary, 'Saga');
    }

    /**
     * @return iterable<string, array{string, class-string<\Throwable>, string}>
     */
    public static function refusals(): iterable
    {
        yield 'a path that leaves the library' => ['/../x', InvalidBookPathException::class, 'Invalid shelf path.'];
        yield 'the root' => ['/', InvalidBookPathException::class, 'Invalid shelf path.'];
        yield 'a deeper folder' => ['/Overlord/Part 2', InvalidBookPathException::class, 'A shelf must be a folder at the root of the library.'];
        yield 'a missing folder' => ['/Missing', ShelfFolderNotFoundException::class, 'This folder does not exist in the library.'];
        yield 'another letter case' => ['/overlord', ShelfFolderNotFoundException::class, 'This folder does not exist in the library.'];
        yield 'a file' => ['/Root.epub', ShelfFolderNotFoundException::class, 'This folder does not exist in the library.'];
        yield 'a folder with a shelf' => ['/Saga', ShelfConflictException::class, 'This folder already has a shelf.'];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('refusals')]
    public function testThePreviewAndTheCreationRefuseTheSameFolders(string $path, string $exception, string $message): void
    {
        $this->book('/Root.epub');
        $this->book('/Overlord/Part 2/Vol 1.epub');
        $this->book('/Saga/Vol 1.epub', shelf: $this->shelf(5, 'Saga', '/Saga'));
        $creator = $this->creator();

        foreach ([fn () => $creator->preview($this->library, $path), fn () => $creator->create($this->library, $path, 'A name')] as $action) {
            try {
                $action();
                $this->fail('The folder must be refused.');
            } catch (InvalidBookPathException|ShelfFolderNotFoundException|ShelfConflictException $e) {
                $this->assertSame([$exception, $message], [$e::class, $e->getMessage()]);
            }
        }
        $this->assertNothingSaved();
    }

    public function testTheFilesNotRegisteredYetAreCounted(): void
    {
        $this->book('/Overlord/Vol 1.epub');
        $this->file('/Overlord/Vol 2.epub');
        $this->file('/Overlord/Part 2/Deep/VOL 3.EPUB');
        $this->file('/Overlord/.hidden/Vol 4.epub');
        // Being extracted by the file manager
        $this->file('/Overlord/.fm-uploads/0123/Vol 5.epub');
        $this->file('/Overlord/Part 2/.fm-uploads/0123/Vol 6.epub');
        $this->file('/Overlord/notes.txt');
        $this->file('/Overlord/epub');
        // Not in the folder
        $this->file('/Overlord 2/Vol 1.epub');
        $this->file('/Root.epub');

        $preview = $this->creator()->preview($this->library, '/Overlord');

        $this->assertSame(['/Overlord/Vol 1.epub'], array_column($preview->books, 'url'));
        $this->assertSame(3, $preview->unregisteredCount);
    }

    public function testLinksAreNotCounted(): void
    {
        $this->file('/Overlord/Vol 1.epub');
        $outside = dirname($this->fixture->createFile('outside/Vol 1.epub', 'file'));
        symlink($outside, $this->fixture->path('library/Overlord/Linked folder'));
        symlink($outside . '/Vol 1.epub', $this->fixture->path('library/Overlord/Linked.epub'));
        symlink($outside . '/gone.epub', $this->fixture->path('library/Overlord/Broken.epub'));
        // A loop
        symlink($this->fixture->path('library/Overlord'), $this->fixture->path('library/Overlord/Loop'));
        symlink($outside, $this->fixture->path('library/Linked'));

        $this->assertSame(1, $this->creator()->preview($this->library, '/Overlord')->unregisteredCount);
        $this->assertSame(0, $this->creator()->preview($this->library, '/Linked')->unregisteredCount);
    }

    public function testFoldersThatCannotBeReadDoNotBreakThePreview(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every folder.');
        }
        $this->book('/Overlord/Vol 1.epub');
        $this->file('/Overlord/Vol 2.epub');
        $this->file('/Overlord/Locked/Vol 3.epub');
        $locked = $this->fixture->path('library/Overlord/Locked');
        $folder = $this->fixture->path('library/Overlord');
        try {
            chmod($locked, 0);
            $partial = $this->creator()->preview($this->library, '/Overlord');
            chmod($folder, 0);
            $unreadable = $this->creator()->preview($this->library, '/Overlord');
        } finally {
            chmod($folder, 0755);
            chmod($locked, 0755);
        }

        $this->assertSame(1, $partial->unregisteredCount, 'The files that can be seen');
        $this->assertNull($unreadable->unregisteredCount);
        $this->assertCount(1, $unreadable->books, 'The registered books are still listed');
    }
}
