<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Service\BookFileLocator;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A path relative to a library turned into the absolute path of a file, on a real temporary library folder:
 * - normalize(): the form stored as Book::$url; ".." and "." segments, backslashes and NUL bytes are refused, while
 *   dots inside a name ("I see.. Dragon summoning.epub") are legitimate;
 * - locate(): missing files and folders are "not found", a link leading outside the library (also to a sibling folder
 *   whose name starts like the library's) is refused, a link staying inside is followed;
 * - locateBook(): the file of a registered book.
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

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Test library');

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
}
