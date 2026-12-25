<?php

namespace App\Tests\CoreBundle\Flysystem;

use App\AnimeBundle\Model\Library\Library as AnimeLibrary;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\BooksBundle\Controller\ApiFilesController;
use App\BooksBundle\Entity\Library;
use App\CoreBundle\Flysystem\SharedFolderAdapter;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use PHPUnit\Framework\TestCase;

/**
 * The adapter of the shared folders (the file managers, the anime library, the books libraries): the chmod() Flysystem does after a write may fail on a file that
 * another user owns (only the owner may change a mode), and that is not an error; on a file of this process the
 * mode is set as before, and any other failure still throws. A root folder that is not there is created, and a symbolic
 * link breaks a listing, unless the caller asks otherwise.
 */
class SharedFolderAdapterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shared-folder-adapter-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testAWriteGivesTheConfiguredModeToAFileOfThisProcess(): void
    {
        $filesystem = new Filesystem(
            new SharedFolderAdapter($this->dir, new PortableVisibilityConverter(filePublic: 0664, directoryPublic: 02775)),
            [Config::OPTION_VISIBILITY => 'public'],
        );
        touch($this->dir . '/notes.txt');
        chmod($this->dir . '/notes.txt', 0600);

        $filesystem->write('notes.txt', 'new content');

        $this->assertSame('new content', file_get_contents($this->dir . '/notes.txt'));
        clearstatcache();
        $this->assertSame(0664, fileperms($this->dir . '/notes.txt') & 0777);
    }

    public function testTheModeOfAFileOfAnotherUserIsLeftAsItIs(): void
    {
        // A real file of another user (root): its chmod() fails for this process, as it does for a file copied over
        // Samba by the owner of the shared folder when PHP-FPM runs as www-data. Nothing is written to it
        $location = '/etc';
        $file = 'hostname';
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0 || !is_file("$location/$file") || fileowner("$location/$file") !== 0) {
            $this->markTestSkipped('Needs a non-root process and a root-owned /etc/hostname.');
        }
        $mode = fileperms("$location/$file") & 0777;

        (new SharedFolderAdapter($location, new PortableVisibilityConverter()))->setVisibility($file, 'public');

        clearstatcache();
        $this->assertSame($mode, fileperms("$location/$file") & 0777);
    }

    public function testTheFileManagerWritesThroughTheSharedFolderAdapter(): void
    {
        $library = (new Library())->setName('Test')->setBasePath($this->dir);
        $controller = new ApiFilesController();
        $controller->setLibrary($library);
        file_put_contents($this->dir . '/notes.txt', 'old');
        chmod($this->dir . '/notes.txt', 0600);

        $filesystem = $controller->getFilesystem();
        $filesystem->write('notes.txt', 'saved from the file manager');

        $this->assertInstanceOf(SharedFolderAdapter::class, (new \ReflectionProperty(Filesystem::class, 'adapter'))->getValue($filesystem));
        $this->assertSame('saved from the file manager', file_get_contents($this->dir . '/notes.txt'));
        clearstatcache();
        $this->assertSame(0664, fileperms($this->dir . '/notes.txt') & 0777);
    }

    public function testTheAnimeLibrariesAndTheBooksLibrariesUseItToo(): void
    {
        $adapter = new \ReflectionProperty(Filesystem::class, 'adapter');

        $this->assertInstanceOf(SharedFolderAdapter::class, $adapter->getValue(new AnimeStorage(new LibraryRoots($this->dir, $this->dir))->of(AnimeLibrary::series)));
        $this->assertInstanceOf(SharedFolderAdapter::class, $adapter->getValue(new AnimeStorage(new LibraryRoots($this->dir, $this->dir))->of(AnimeLibrary::films)));
        $this->assertInstanceOf(SharedFolderAdapter::class, $adapter->getValue((new Library())->setName('Test')->setBasePath($this->dir)->getFilesystem()));
    }

    public function testARootThatIsNotThereIsCreatedOnlyWhenAsked(): void
    {
        $missing = $this->dir . '/not mounted';

        $lazy = new Filesystem(new SharedFolderAdapter($missing, lazyRootCreation: true));
        $this->assertFalse($lazy->directoryExists('Saga'));
        $this->assertSame([], $lazy->listContents('/', true)->toArray());
        $this->assertDirectoryDoesNotExist($missing, 'Reading creates nothing');

        new SharedFolderAdapter($missing);
        $created = is_dir($missing);
        rmdir($missing);
        $this->assertTrue($created, 'The default of Flysystem, which the file managers and the anime library keep');
    }

    public function testLinksCanBeLeftOutOfAListing(): void
    {
        touch($this->dir . '/notes.txt');
        symlink($this->dir . '/notes.txt', $this->dir . '/link.txt');
        $paths = static fn (Filesystem $filesystem): array => array_map(static fn (StorageAttributes $item): string => $item->path(), $filesystem->listContents('/')->toArray());

        $this->assertSame(['notes.txt'], $paths(new Filesystem(new SharedFolderAdapter($this->dir, linkHandling: SharedFolderAdapter::SKIP_LINKS))));
        $this->expectException(UnableToListContents::class);
        $paths(new Filesystem(new SharedFolderAdapter($this->dir)));
    }

    public function testAFailureOnAMissingFileStillThrows(): void
    {
        $this->expectException(UnableToSetVisibility::class);

        (new SharedFolderAdapter($this->dir))->setVisibility('missing.txt', 'public');
    }
}
