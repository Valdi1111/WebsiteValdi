<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Exception\InvalidLibraryFolderException;
use App\BooksBundle\Service\LibraryRoots;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * BOOKS_LIBRARY_ROOTS, on temporary folders: what of the variable counts, which folders below the roots can become a
 * library, and that nothing outside them can, whatever the admin types: "..", links, folders that only start with the
 * name of a root.
 */
class LibraryRootsTest extends KernelTestCase
{
    private EpubFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        foreach (['media/Novel', 'media/Novel 2/Saga', 'media/.hidden', 'media2', 'outside/Secret', 'disk/Comics'] as $folder) {
            mkdir($this->fixture->path($folder), recursive: true);
        }
        $this->fixture->createFile('media/notes.txt', 'a file');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['BOOKS_LIBRARY_ROOTS'], $_ENV['BOOKS_LIBRARY_ROOTS']);
        $this->fixture->cleanup();
        parent::tearDown();
    }

    private function roots(string ...$roots): LibraryRoots
    {
        return new LibraryRoots(array_map($this->fixture->path(...), array_values($roots)));
    }

    private function assertRefused(string $message, LibraryRoots $roots, string $folder): void
    {
        try {
            $roots->resolve($folder);
        } catch (InvalidLibraryFolderException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }
        $this->fail(sprintf('"%s" must be refused.', $folder));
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

    public function testWithoutRootsNothingCanBeAdded(): void
    {
        $this->assertSame([], $this->roots()->folders());
        $this->assertRefused('No library can be added: BOOKS_LIBRARY_ROOTS lists no folder.', $this->roots(), $this->fixture->path('media/Novel'));
        // "/" alone is the same as nothing
        $this->assertRefused('No library can be added: BOOKS_LIBRARY_ROOTS lists no folder.', new LibraryRoots(['/']), $this->fixture->path('media/Novel'));
    }

    public function testTheFoldersThatCanBeALibrary(): void
    {
        $roots = $this->roots('media');
        $path = $this->fixture->path(...);

        $this->assertSame($path('media/Novel'), $roots->resolve($path('media/Novel')));
        $this->assertSame($path('media/Novel'), $roots->resolve(' ' . $path('media//Novel/') . ' '), 'A trailing slash, spaces around');
        $this->assertSame($path('media/Novel'), $roots->resolve($path('media/Novel 2/../Novel')));
        $this->assertSame($path('media/Novel 2/Saga'), $roots->resolve($path('media/Novel 2/Saga')), 'At any depth');
        $this->assertSame($path('media'), $roots->resolve($path('media')), 'A root itself');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        $outside = 'This folder is not inside one of the allowed folders.';
        yield 'a folder outside' => ['{dir}/outside/Secret', $outside];
        yield 'one that does not exist, outside: the same answer' => ['{dir}/outside/Missing', $outside];
        yield 'a folder that starts with the name of the root' => ['{dir}/media2', $outside];
        yield 'above the root' => ['{dir}', $outside];
        yield 'out through ".."' => ['{dir}/media/../outside/Secret', $outside];
        yield 'the whole disk' => ['/', $outside];
        yield 'a relative path' => ['media/Novel', 'Write the whole path of the folder, starting with "/".'];
        yield 'nothing' => ['  ', 'Write the whole path of the folder, starting with "/".'];
        yield 'a NUL byte' => ["{dir}/media/\0Novel", 'Write the whole path of the folder, starting with "/".'];
        yield 'a missing folder' => ['{dir}/media/Missing', 'This folder does not exist on the server.'];
        yield 'a file' => ['{dir}/media/notes.txt', 'This folder does not exist on the server.'];
        yield 'a link out of the root' => ['{dir}/media/Linked', 'This folder is a link that leads out of the allowed folders.'];
        yield 'a folder reached through that link' => ['{dir}/media/Linked/Secret', 'This folder is a link that leads out of the allowed folders.'];
    }

    #[DataProvider('refusals')]
    public function testTheFoldersThatCannot(string $folder, string $message): void
    {
        symlink($this->fixture->path('outside'), $this->fixture->path('media/Linked'));

        $this->assertRefused($message, $this->roots('media'), str_replace('{dir}', $this->fixture->getDir(), $folder));
    }

    public function testAFolderTheServerCannotRead(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root reads every folder.');
        }
        $locked = $this->fixture->path('media/Novel');
        try {
            foreach ([0, 0600, 0300] as $mode) {
                chmod($locked, $mode);
                $this->assertRefused('The server cannot read this folder.', $this->roots('media'), $locked);
                $this->assertNotContains($locked, $this->roots('media')->folders());
            }
        } finally {
            chmod($locked, 0755);
        }
    }

    public function testARootThatIsALink(): void
    {
        // The disk is mounted elsewhere and linked where the admin knows it
        symlink($this->fixture->path('disk'), $this->fixture->path('books'));
        $roots = $this->roots('books');
        $real = $this->fixture->path('disk/Comics');

        $this->assertSame($real, $roots->resolve($this->fixture->path('books/Comics')));
        $this->assertSame($real, $roots->resolve($real), 'Its real path is accepted too');
        $this->assertSame([$real], $roots->folders());
    }

    public function testARootThatLeadsToTheWholeDiskIsNotOne(): void
    {
        symlink('/', $this->fixture->path('everything'));
        $roots = $this->roots('everything');

        $this->assertSame([], $roots->folders());
        $this->assertRefused('This folder is a link that leads out of the allowed folders.', $roots, $this->fixture->path('everything/etc'));
        $this->assertRefused('This folder is not inside one of the allowed folders.', $roots, '/etc');
    }

    public function testTheFoldersOffered(): void
    {
        symlink($this->fixture->path('outside'), $this->fixture->path('media/Linked out'));
        symlink($this->fixture->path('media/Novel'), $this->fixture->path('media/Linked in'));
        mkdir($this->fixture->path('media/novel 10'));

        $folders = $this->roots('media', 'disk', 'not mounted')->folders();

        $this->assertSame(array_map($this->fixture->path(...), [
            'disk/Comics',
            'media/Novel',
            'media/Novel 2',
            'media/novel 10',
        ]), $folders, 'The first level only: no file, no hidden folder, no link out, a linked folder once');
    }

    public function testTheFoldersInsideAnotherOne(): void
    {
        foreach (['Saga 10', '.hidden', 'Saga/Volume 1'] as $folder) {
            mkdir($this->fixture->path('media/Novel 2/' . $folder), recursive: true);
        }
        symlink($this->fixture->path('outside'), $this->fixture->path('media/Novel 2/Linked out'));
        $roots = $this->roots('media');

        $this->assertSame(
            [$this->fixture->path('media/Novel 2/Saga'), $this->fixture->path('media/Novel 2/Saga 10')],
            $roots->foldersIn($this->fixture->path('media/Novel 2') . '/'),
            'One level, with the rules of the first one',
        );
        $this->assertSame([$this->fixture->path('media/Novel 2/Saga/Volume 1')], $roots->foldersIn($this->fixture->path('media/Novel 2/Saga')));
        $this->assertSame([], $roots->foldersIn($this->fixture->path('media/Novel')));
        $this->assertSame($roots->folders(), $roots->foldersIn($this->fixture->path('media')));
    }

    public function testNothingOutsideTheRootsIsListed(): void
    {
        symlink($this->fixture->path('outside'), $this->fixture->path('media/Linked out'));
        $roots = $this->roots('media');

        foreach (['outside', 'media2', 'media/../outside', 'media/Linked out', 'media/Missing', 'media/notes.txt'] as $folder) {
            try {
                $roots->foldersIn($this->fixture->path($folder));
                $this->fail(sprintf('The folders of "%s" must not be listed.', $folder));
            } catch (InvalidLibraryFolderException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
