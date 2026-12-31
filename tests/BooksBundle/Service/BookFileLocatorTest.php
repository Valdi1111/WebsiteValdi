<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Model\BookFileStatus;
use App\BooksBundle\Service\BookFileLocator;
use App\Tests\BooksBundle\Epub\EpubFixture;
use League\Flysystem\FileAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * A path relative to a library turned into the absolute path of a file, on a real temporary library folder:
 * - normalize(): the form stored as Book::$url; ".." and "." segments, backslashes and NUL bytes are refused, while
 *   dots inside a name ("I see.. Dragon summoning.epub") are legitimate;
 * - locate(): missing files and folders are "not found", a link leading outside the library (also to a sibling folder
 *   whose name starts like the library's) is refused, a link staying inside is followed;
 * - locateBook(): the file of a registered book;
 * - a library folder that is gone, or empty (the mount point of a disk that is not mounted), is "unavailable", not a
 *   missing file;
 * - status() and findMissing(): the same distinction for one book and for all of them, links included;
 * - findEpubs(): not the files that the file manager is still extracting;
 * - a library that cannot be reached is logged, a missing file is not.
 */
class BookFileLocatorTest extends TestCase
{
    private EpubFixture $fixture;
    private BookFileLocator $locator;
    private Library $library;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->locator = new BookFileLocator();
        $this->fixture->createFile('library/Saga/Vol 1.epub', 'one');
        $this->fixture->createFile('library/I see.. Dragon summoning.epub', 'dragon');
        $this->fixture->createFile('library/..hidden/Vol...epub', 'dots');
        $this->fixture->createFile('library-other/Secret.epub', 'sibling');
        $this->fixture->createFile('outside/Secret.epub', 'outside');
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->path('library'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function link(string $target, string $link): void
    {
        if (!function_exists('symlink') || !@symlink($this->fixture->path($target), $this->fixture->path($link))) {
            $this->markTestSkipped('Symbolic links are not supported here.');
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validPaths(): iterable
    {
        yield 'as stored' => ['/Saga/Vol 1.epub', '/Saga/Vol 1.epub'];
        yield 'without the leading slash' => ['Saga/Vol 1.epub', '/Saga/Vol 1.epub'];
        yield 'doubled slashes' => ['//Saga///Vol 1.epub', '/Saga/Vol 1.epub'];
        yield 'trailing slash' => ['/Saga/', '/Saga'];
        yield 'two dots inside a name' => ['/I see.. Dragon summoning.epub', '/I see.. Dragon summoning.epub'];
        yield 'name starting with two dots' => ['/..hidden/Vol...epub', '/..hidden/Vol...epub'];
        yield 'three dots' => ['/.../a.epub', '/.../a.epub'];
        yield 'name ending with a dot' => ['/Vol 1./a.epub', '/Vol 1./a.epub'];
        yield 'unicode' => ['/本/表紙 – 1.epub', '/本/表紙 – 1.epub'];
    }

    #[DataProvider('validPaths')]
    public function testNormalize(string $path, string $expected): void
    {
        $this->assertSame($expected, $this->locator->normalize($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPaths(): iterable
    {
        yield 'empty' => [''];
        yield 'only slashes' => ['//'];
        yield 'parent at the start' => ['../outside/Secret.epub'];
        yield 'parent after the root' => ['/../outside/Secret.epub'];
        yield 'parent in the middle' => ['/Saga/../../outside/Secret.epub'];
        yield 'parent at the end' => ['/Saga/..'];
        yield 'only parent' => ['..'];
        yield 'current folder' => ['/Saga/./Vol 1.epub'];
        yield 'only current folder' => ['.'];
        yield 'backslash' => ['/Saga\\Vol 1.epub'];
        yield 'backslash traversal' => ['..\\outside\\Secret.epub'];
        yield 'NUL byte' => ["/Saga/Vol 1.epub\0.jpg"];
    }

    #[DataProvider('invalidPaths')]
    public function testNormalizeRefuses(string $path): void
    {
        $this->expectException(InvalidBookPathException::class);

        $this->locator->normalize($path);
    }

    #[DataProvider('invalidPaths')]
    public function testLocateRefuses(string $path): void
    {
        $this->expectException(InvalidBookPathException::class);

        $this->locator->locate($this->library, $path);
    }

    public function testLocatesAFileOfTheLibrary(): void
    {
        $this->assertSame($this->fixture->path('library/Saga/Vol 1.epub'), $this->locator->locate($this->library, '/Saga/Vol 1.epub'));
        $this->assertSame($this->fixture->path('library/Saga/Vol 1.epub'), $this->locator->locate($this->library, 'Saga//Vol 1.epub'));
        $this->assertSame($this->fixture->path('library/I see.. Dragon summoning.epub'), $this->locator->locate($this->library, '/I see.. Dragon summoning.epub'));
        $this->assertSame($this->fixture->path('library/..hidden/Vol...epub'), $this->locator->locate($this->library, '/..hidden/Vol...epub'));
    }

    public function testTheBasePathMayEndWithASlash(): void
    {
        $this->library->setBasePath($this->fixture->path('library') . '/');

        $this->assertSame($this->fixture->path('library/Saga/Vol 1.epub'), $this->locator->locate($this->library, '/Saga/Vol 1.epub'));
    }

    public function testAMissingFileIsNotFound(): void
    {
        $this->expectException(BookFileNotFoundException::class);

        $this->locator->locate($this->library, '/Saga/Vol 2.epub');
    }

    public function testAFolderIsNotFound(): void
    {
        $this->expectException(BookFileNotFoundException::class);

        $this->locator->locate($this->library, '/Saga');
    }

    public function testAnAbsolutePathIsReadInsideTheLibrary(): void
    {
        // "/etc/passwd" names <library>/etc/passwd, never the file of the system
        $this->expectException(BookFileNotFoundException::class);

        $this->locator->locate($this->library, '/etc/passwd');
    }

    public function testALibraryWithoutFolderIsAnError(): void
    {
        $this->library->setBasePath($this->fixture->path('no-such-library'));

        $this->expectException(LibraryUnavailableException::class);
        $this->expectExceptionMessage('Test library');

        $this->locator->locate($this->library, '/Saga/Vol 1.epub');
    }

    public function testAnEmptyLibraryFolderIsUnavailable(): void
    {
        mkdir($this->fixture->path('unmounted'));
        $this->library->setBasePath($this->fixture->path('unmounted'));

        $this->expectException(LibraryUnavailableException::class);
        $this->expectExceptionMessage('may not be mounted');

        $this->locator->locate($this->library, '/Saga/Vol 1.epub');
    }

    public function testAFileLinkLeadingOutsideIsRefused(): void
    {
        $this->link('outside/Secret.epub', 'library/Saga/Linked.epub');

        $this->expectException(InvalidBookPathException::class);
        $this->expectExceptionMessage('outside the library');

        $this->locator->locate($this->library, '/Saga/Linked.epub');
    }

    public function testAFolderLinkLeadingOutsideIsRefused(): void
    {
        $this->link('outside', 'library/Linked');

        $this->expectException(InvalidBookPathException::class);

        $this->locator->locate($this->library, '/Linked/Secret.epub');
    }

    public function testALinkToASiblingFolderWithTheSamePrefixIsRefused(): void
    {
        // ".../library-other" starts with ".../library": the check must compare whole folders
        $this->link('library-other/Secret.epub', 'library/Sibling.epub');

        $this->expectException(InvalidBookPathException::class);

        $this->locator->locate($this->library, '/Sibling.epub');
    }

    public function testALinkStayingInsideTheLibraryIsFollowed(): void
    {
        $this->link('library/Saga/Vol 1.epub', 'library/Alias.epub');

        $this->assertSame($this->fixture->path('library/Saga/Vol 1.epub'), $this->locator->locate($this->library, '/Alias.epub'));
    }

    public function testABrokenLinkIsNotFound(): void
    {
        $this->link('outside/Nothing.epub', 'library/Broken.epub');

        $this->expectException(BookFileNotFoundException::class);

        $this->locator->locate($this->library, '/Broken.epub');
    }

    public function testALibraryReachedThroughALinkStillServesItsFiles(): void
    {
        $this->link('library', 'library-link');
        $this->library->setBasePath($this->fixture->path('library-link'));

        $this->assertSame($this->fixture->path('library/Saga/Vol 1.epub'), $this->locator->locate($this->library, '/Saga/Vol 1.epub'));
    }

    public function testLocatesTheFileOfABook(): void
    {
        $book = (new Book())->setUrl('/Saga/Vol 1.epub')->setLibrary($this->library);

        $this->assertSame($this->fixture->path('library/Saga/Vol 1.epub'), $this->locator->locateBook($book));
    }

    public function testABookWithATraversalUrlIsRefused(): void
    {
        $book = (new Book())->setUrl('/../outside/Secret.epub')->setLibrary($this->library);

        $this->expectException(InvalidBookPathException::class);

        $this->locator->locateBook($book);
    }

    public function testABookWithoutLibraryHasNoFile(): void
    {
        $book = (new Book())->setUrl('/Saga/Vol 1.epub');
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);

        $this->expectException(BookFileNotFoundException::class);
        $this->expectExceptionMessage('Book 7');

        $this->locator->locateBook($book);
    }

    public function testStatusOfABook(): void
    {
        $status = fn (string $url): BookFileStatus => $this->locator->status((new Book())->setUrl($url)->setLibrary($this->library));

        $this->assertSame(BookFileStatus::Available, $status('/Saga/Vol 1.epub'));
        $this->assertSame(BookFileStatus::Missing, $status('/Saga/Vol 2.epub'));
        $this->assertSame(BookFileStatus::Missing, $status('/Saga'), 'A folder is not the file');
        $this->assertSame(BookFileStatus::Missing, $status('/../outside/Secret.epub'), 'Never served');
        $this->assertSame(BookFileStatus::Missing, $this->locator->status((new Book())->setUrl('/Saga/Vol 1.epub')), 'No library');

        $this->library->setBasePath($this->fixture->path('no-such-library'));
        $this->assertSame(BookFileStatus::LibraryUnavailable, $status('/Saga/Vol 1.epub'));
    }

    public function testALinkIsJudgedTheSameForOneBookAndForAllOfThem(): void
    {
        $this->link('outside/Secret.epub', 'library/Saga/Linked.epub');
        $this->link('outside', 'library/Linked');
        $this->link('library/Saga/Vol 1.epub', 'library/Alias.epub');
        $expected = [
            '/Saga/Linked.epub' => BookFileStatus::Missing,
            '/Linked/Secret.epub' => BookFileStatus::Missing,
            '/Alias.epub' => BookFileStatus::Available,
        ];

        foreach ($expected as $url => $status) {
            $this->assertSame($status, $this->locator->status((new Book())->setUrl($url)->setLibrary($this->library)), $url);
            $this->assertSame($status === BookFileStatus::Missing ? [1] : [], $this->locator->findMissing($this->library, [['id' => 1, 'url' => $url]]), $url);
        }
    }

    public function testALibraryThatCannotBeReachedIsLogged(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
        $locator = new BookFileLocator($logger);
        $book = (new Book())->setUrl('/Saga/Vol 2.epub')->setLibrary($this->library);

        $this->assertSame(BookFileStatus::Missing, $locator->status($book));
        $this->assertSame([], $logger->lines, 'The site shows a missing file');

        mkdir($this->fixture->path('unmounted'));
        foreach (['unmounted', 'no-such-library'] as $folder) {
            $this->library->setBasePath($this->fixture->path($folder));
            $this->assertSame(BookFileStatus::LibraryUnavailable, $locator->status($book));
        }
        $this->assertSame([
            'error: The folder of library "Test library" is empty or cannot be read: its disk may not be mounted.',
            'error: The folder of library "Test library" does not exist.',
        ], $logger->lines);
    }

    public function testFindMissing(): void
    {
        $this->assertSame([2, 4, 5], $this->locator->findMissing($this->library, [
            ['id' => 1, 'url' => '/Saga/Vol 1.epub'],
            ['id' => 2, 'url' => '/Saga/Vol 2.epub'],
            ['id' => 3, 'url' => '/I see.. Dragon summoning.epub'],
            ['id' => 4, 'url' => '/Saga'],
            ['id' => 5, 'url' => '/../outside/Secret.epub'],
        ]));
        $this->assertSame([], $this->locator->findMissing($this->library, []));
    }

    public function testFindMissingWithoutTheLibraryFolder(): void
    {
        mkdir($this->fixture->path('unmounted'));
        $books = [['id' => 1, 'url' => '/Saga/Vol 1.epub']];
        $this->library->setBasePath($this->fixture->path('unmounted'));
        $this->assertSame([], $this->locator->findMissing($this->library, []), 'A new library with no books yet');

        foreach (['unmounted', 'no-such-library'] as $folder) {
            $this->library->setBasePath($this->fixture->path($folder));
            try {
                $this->locator->findMissing($this->library, $books);
                $this->fail(sprintf('"%s" must be reported as unavailable.', $folder));
            } catch (LibraryUnavailableException $e) {
                $this->assertStringContainsString('Test library', $e->getMessage());
            }
        }
    }

    /**
     * The archive that the file manager extracts has its files there, with their names, until it is whole.
     */
    public function testFindEpubsLeavesOutTheTemporaryFolderOfTheFileManager(): void
    {
        $this->fixture->createFile('library/.fm-uploads/0123/Saga/Vol 2.epub', 'half');
        $this->fixture->createFile('library/Saga/.fm-uploads/0123/Vol 3.epub', 'half');

        $find = fn (string $folder): array => array_map(static fn (FileAttributes $file): string => $file->path(), $this->locator->findEpubs($this->library, $folder));

        $this->assertEqualsCanonicalizing(['Saga/Vol 1.epub', 'I see.. Dragon summoning.epub', '..hidden/Vol...epub'], $find('/'));
        $this->assertSame(['Saga/Vol 1.epub'], $find('/Saga'));
    }
}
