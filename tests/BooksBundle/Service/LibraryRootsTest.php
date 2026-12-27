<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Service\LibraryRoots;
use App\CoreBundle\Exception\InvalidLibraryFolderException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * BOOKS_LIBRARY_ROOTS: what of the variable counts, and its name in the message of a site where no library can be
 * added. The folders below the roots are covered by the LibraryRootsTest of CoreBundle.
 */
class LibraryRootsTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['BOOKS_LIBRARY_ROOTS'], $_ENV['BOOKS_LIBRARY_ROOTS']);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function variables(): iterable
    {
        yield 'empty: adding is off' => ['', [], []];
        yield 'one folder' => ['/media', ['/media'], []];
        yield 'several, with spaces, a trailing slash and an empty entry' => [' /media/Novels/ , /srv/Comics,,', ['/media/Novels', '/srv/Comics'], []];
        yield 'twice the same' => ['/media,/media/', ['/media'], []];
        yield 'a comma in the name, quoted' => ['"/media/Books, old",/srv', ['/media/Books, old', '/srv'], []];
        yield 'relative paths and the whole disk are ignored' => ['media,./x,/,//,/media/..,/srv', ['/srv'], ['media', './x', '/', '//', '/media/..']];
        yield 'nothing left' => ['/', [], ['/']];
    }

    /**
     * @param list<string> $roots
     * @param list<string> $ignored
     */
    #[DataProvider('variables')]
    public function testTheVariable(string $value, array $roots, array $ignored): void
    {
        $_SERVER['BOOKS_LIBRARY_ROOTS'] = $_ENV['BOOKS_LIBRARY_ROOTS'] = $value;
        self::bootKernel();

        $service = static::getContainer()->get(LibraryRoots::class);

        $this->assertSame($roots, $service->roots());
        $this->assertSame($ignored, $service->ignored());
    }

    public function testTheMessageNamesTheVariable(): void
    {
        $this->expectExceptionObject(new InvalidLibraryFolderException('No library can be added: BOOKS_LIBRARY_ROOTS lists no folder.'));

        new LibraryRoots([])->resolve('/media');
    }
}
