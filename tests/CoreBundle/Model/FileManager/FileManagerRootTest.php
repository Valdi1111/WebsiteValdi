<?php

namespace App\Tests\CoreBundle\Model\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The paths and names the file manager accepts, and where symbolic links may lead.
 */
class FileManagerRootTest extends TestCase
{
    private string $tempDir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/file-manager-root-' . bin2hex(random_bytes(4));
        $this->fs->dumpFile($this->tempDir . '/library/Saga/book.epub', 'book');
        // A folder whose name starts like the root's: a prefix is not enough to be inside
        $this->fs->dumpFile($this->tempDir . '/library-private/file.txt', 'private');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    private function root(string $folder = 'library'): FileManagerRoot
    {
        return new FileManagerRoot($this->tempDir . '/' . $folder);
    }

    private static function assertRefused(int $status, callable $call, string $message = ''): void
    {
        try {
            $call();
        } catch (FileManagerException $e) {
            self::assertSame($status, $e->getStatusCode(), $message);

            return;
        }
        self::fail(trim('Nothing was refused. ' . $message));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedPaths(): iterable
    {
        yield 'root' => ['/', '/'];
        yield 'root, not given' => ['', '/'];
        yield 'folder id, with its trailing slash' => ['/Saga/', '/Saga'];
        yield 'key of the folder tree' => ['/Saga', '/Saga'];
        yield 'without leading slash' => ['Saga/book.epub', '/Saga/book.epub'];
        yield 'empty segments' => ['//Saga//book.epub', '/Saga/book.epub'];
        yield 'something that does not exist yet' => ['/New/Volume 1', '/New/Volume 1'];
        yield 'dots inside a name' => ['/I see.. Dragon summoning.epub', '/I see.. Dragon summoning.epub'];
        yield 'a name made of dots' => ['/...', '/...'];
        yield 'a hidden file' => ['/.plexmatch', '/.plexmatch'];
        yield 'a tilde is a plain character' => ['~', '/~'];
    }

    #[DataProvider('acceptedPaths')]
    public function testPathsHaveOneForm(string $clientPath, string $expected): void
    {
        self::assertSame($expected, $this->root()->path($clientPath));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedPaths(): iterable
    {
        yield 'parent' => ['..'];
        yield 'parent segment first' => ['/../library-private'];
        yield 'parent segment last' => ['/Saga/..'];
        yield 'parent segment that stays inside' => ['/Saga/../Saga'];
        yield 'current folder segment' => ['/./Saga'];
        yield 'backslash' => ['/Saga\\book.epub'];
        yield 'NUL byte' => ["/Saga\0"];
        yield 'longer than any path' => ['/' . str_repeat('a/', PHP_MAXPATHLEN)];
    }

    #[DataProvider('refusedPaths')]
    public function testPathsThatAreNotPlainAreRefused(string $clientPath): void
    {
        self::assertRefused(400, fn () => $this->root()->path($clientPath));
    }

    public function testTheRootIsNotAnEntry(): void
    {
        foreach (['/', '', '//'] as $clientPath) {
            self::assertRefused(400, fn () => $this->root()->entry($clientPath), sprintf('"%s"', $clientPath));
        }
        self::assertSame('/Saga', $this->root()->entry('/Saga/'));
    }

    public function testAFolderToListExists(): void
    {
        self::assertSame('/', $this->root()->folder(''));
        self::assertSame('/Saga', $this->root()->folder('/Saga/'));
        self::assertRefused(404, fn () => $this->root()->folder('/Nothing'));
        self::assertRefused(404, fn () => $this->root()->folder('/Saga/book.epub'));
        // Not a pattern either
        self::assertRefused(404, fn () => $this->root()->folder('/S*'));
    }

    public function testANameIsOneSegment(): void
    {
        foreach (['', ' ', '.', '..', 'a/b', '/a', 'a/', 'a\\b', "a\0b"] as $name) {
            self::assertRefused(400, fn () => $this->root()->child('/Saga', $name), json_encode($name));
        }
        self::assertSame('/Saga/Volume 1', $this->root()->child('/Saga', 'Volume 1'));
        self::assertSame('/Volume 1', $this->root()->child('/', 'Volume 1'));
    }

    public function testAnUploadedFileMayHaveSubFolders(): void
    {
        foreach (['', ' ', 'folder/', '../a.txt', 'folder/../../a.txt', './a.txt', 'a\\b.txt'] as $path) {
            self::assertRefused(400, fn () => $this->root()->descendant('/Saga', $path), json_encode($path));
        }
        self::assertSame('/Saga/a.txt', $this->root()->descendant('/Saga', 'a.txt'));
        self::assertSame('/Folder/Volume 1/a.txt', $this->root()->descendant('/', 'Folder/Volume 1/a.txt'));

        // The disk counts bytes: 85 of these letters are 255
        $longest = str_repeat("\u{3042}", 85);
        self::assertSame("/$longest/$longest", $this->root()->descendant('/', "$longest/$longest"));
        foreach ([$longest . 'a', $longest . 'a/a.txt'] as $path) {
            self::assertRefused(400, fn () => $this->root()->descendant('/', $path), $path);
        }
    }

    public function testLinksAreFollowedOnlyInsideTheRoot(): void
    {
        $library = $this->tempDir . '/library';
        symlink($library . '/Saga', $library . '/inside');
        symlink('Saga/book.epub', $library . '/relative.epub');
        symlink($this->tempDir . '/library-private', $library . '/outside');
        symlink($this->tempDir . '/library-private/new.txt', $library . '/broken');

        $root = $this->root();
        self::assertSame('/inside/book.epub', $root->path('/inside/book.epub'));
        self::assertSame('/inside/new.txt', $root->path('/inside/new.txt'));
        self::assertSame('/relative.epub', $root->path('/relative.epub'));
        // The link, what is behind it, and what would be created behind it
        foreach (['/outside', '/outside/file.txt', '/outside/new/file.txt', '/broken', '/broken/new.txt'] as $path) {
            self::assertRefused(404, fn () => $root->path($path), $path);
        }

        $shown = [];
        foreach (new \FilesystemIterator($library) as $entry) {
            if ($root->shows($entry)) {
                $shown[] = $entry->getFilename();
            }
        }
        sort($shown);
        self::assertSame(['Saga', 'inside', 'relative.epub'], $shown);
    }

    public function testANameUsedByABrokenLinkIsTaken(): void
    {
        symlink($this->tempDir . '/nowhere', $this->tempDir . '/library/broken');

        self::assertTrue($this->root()->isTaken('/broken'));
        self::assertTrue($this->root()->isTaken('/Saga'));
        self::assertFalse($this->root()->isTaken('/free'));
    }

    public function testTheRootMayBeALink(): void
    {
        symlink($this->tempDir . '/library', $this->tempDir . '/link');

        $root = $this->root('link');
        self::assertSame('/Saga/book.epub', $root->path('/Saga/book.epub'));
        self::assertSame($this->tempDir . '/link/Saga/book.epub', $root->absolute('/Saga/book.epub'));
        self::assertRefused(400, fn () => $root->path('/../library'));
    }

    public function testAMissingRootIsUnavailableAndNeverCreated(): void
    {
        self::assertRefused(503, fn () => $this->root('missing'));
        self::assertDirectoryDoesNotExist($this->tempDir . '/missing');
        self::assertRefused(503, fn () => $this->root('library/Saga/book.epub'), 'a file is not a root');
        self::assertRefused(503, static fn () => new FileManagerRoot(''), 'an empty setting is not the current folder');
    }
}
