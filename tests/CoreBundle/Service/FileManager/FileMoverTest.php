<?php

namespace App\Tests\CoreBundle\Service\FileManager;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\PasteFilesMessage;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Service\FileManager\FileMover;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use App\Tests\CoreBundle\InMemoryTaggedFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * A file copied in chunks, with what can go wrong in the middle: whatever happens the original of a move is there until
 * its copy is whole and in its place, and nothing is replaced.
 *
 * copy() never looks at which disk a folder is on, so most of these work on one. testAMoveBetweenTwoDisks() has two.
 */
class FileMoverTest extends TestCase
{
    private const string ID = '0b7a3f0e-5f0c-4a55-9d0a-3d0f6a1c2b11';
    private const int CHUNK = 32 * 1024 ** 2;

    private string $root;
    private Filesystem $fs;
    private InMemoryOpenedFileRepository $openedFiles;
    private InMemoryFileTagRepository $tags;
    private BufferingLogger $logger;
    private FileMover $mover;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir() . '/core-file-mover-' . bin2hex(random_bytes(4));
        $this->fs->dumpFile($this->root . '/from/note.txt', 'note');
        $this->fs->mkdir($this->root . '/to');
        $this->openedFiles = new InMemoryOpenedFileRepository();
        $this->tags = new InMemoryFileTagRepository();
        $this->mover = new FileMover(new LockFactory(new InMemoryStore()), $this->openedFiles, $this->tags->service(), $this->logger = new BufferingLogger());
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        chmod($this->root . '/from', 0755);
        $this->fs->remove($this->root);
    }

    public function testACopyHasTheRightsOfTheSharedFolders(): void
    {
        $this->fs->mkdir($this->root . '/to/deep');
        chmod($this->root . '/from/note.txt', 0600);
        touch($this->root . '/from/note.txt', 1_700_000_000);

        self::assertTrue($this->copy('/from/note.txt', to: '/to/deep'));

        self::assertSame(['.', '..', 'note.txt'], scandir($this->root . '/to/deep'), 'Nothing is left of the temporary file');
        self::assertSame('note', file_get_contents($this->root . '/to/deep/note.txt'));
        self::assertSame('0664', substr(sprintf('%o', fileperms($this->root . '/to/deep/note.txt')), -4));
        self::assertFileExists($this->root . '/from/note.txt');
        self::assertNotSame(1_700_000_000, filemtime($this->root . '/to/deep/note.txt'), 'A copy is a new file');
    }

    public function testAMoveKeepsTheTimeAndWhatIsRememberedOfTheFile(): void
    {
        touch($this->root . '/from/note.txt', 1_700_000_000);
        $this->openedFiles->savePosition(self::user(), 'videos', '/from/note.txt', 10, 100);

        self::assertTrue($this->copy('/from/note.txt', move: true));

        self::assertFileDoesNotExist($this->root . '/from/note.txt');
        self::assertSame(['note', 1_700_000_000], [file_get_contents($this->root . '/to/note.txt'), filemtime($this->root . '/to/note.txt')]);
        self::assertSame(['/to/note.txt'], array_column($this->openedFiles->rows, 'path'));
    }

    public function testTheTagsAreOnTheCopyTooAndFollowAMove(): void
    {
        $this->tags->files->add('videos', [1, 2], ['/from/note.txt']);
        // Of a file that was deleted in some other way
        $this->tags->files->add('videos', [3], ['/to/note.txt']);
        $this->tags->files->add('anime', [4], ['/from/note.txt', '/to/note.txt']);

        self::assertTrue($this->copy('/from/note.txt'));
        self::assertSame(['/from/note.txt' => [1, 2], '/to/note.txt' => [1, 2]], $this->tags->files->findTagsOf('videos', ['/from/note.txt', '/to/note.txt']));

        unlink($this->root . '/to/note.txt');
        $this->tags->files->remove('videos', [2], ['/from/note.txt']);
        self::assertTrue($this->copy('/from/note.txt', move: true));
        self::assertSame(['/to/note.txt' => [1]], $this->tags->files->findTagsOf('videos', ['/from/note.txt', '/to/note.txt']));
        self::assertSame(['/from/note.txt' => [4], '/to/note.txt' => [4]], $this->tags->files->findTagsOf('anime', ['/from/note.txt', '/to/note.txt']));
    }

    public function testACopyIsDoneAlsoWhenTheDatabaseFails(): void
    {
        $tags = new InMemoryFileTagRepository(new class extends InMemoryTaggedFileRepository {
            public function copy(string $fileManager, string $from, string $to): void
            {
                throw new \RuntimeException('MySQL server has gone away');
            }
        });
        $this->mover = new FileMover(new LockFactory(new InMemoryStore()), $this->openedFiles, $tags->service(), $this->logger);

        self::assertTrue($this->copy('/from/note.txt'));

        self::assertSame(['.', '..', 'note.txt'], scandir($this->root . '/to'));
        self::assertSame(['warning'], array_column($this->logger->cleanLogs(), 0));
    }

    public function testALargeFileGoesInChunks(): void
    {
        $size = $this->largeFile();
        $steps = [];

        self::assertTrue($this->copy('/from/film.mkv', move: true, goesOn: function (int $copied) use (&$steps): bool {
            $steps[] = $copied;
            self::assertFileDoesNotExist($this->root . '/to/film.mkv', 'Not before it is whole');
            clearstatcache();
            self::assertSame($copied, filesize($this->temporary()));

            return true;
        }));

        self::assertSame([0, self::CHUNK, 2 * self::CHUNK], $steps);
        self::assertSame($size, filesize($this->root . '/to/film.mkv'));
        self::assertSame('the end', file_get_contents($this->root . '/to/film.mkv', offset: $size - 7));
    }

    public function testAnEmptyFile(): void
    {
        touch($this->root . '/from/empty.txt');

        self::assertTrue($this->copy('/from/empty.txt'));
        self::assertSame('', file_get_contents($this->root . '/to/empty.txt'));
    }

    public function testStoppedInTheMiddle(): void
    {
        $this->largeFile();

        self::assertFalse($this->copy('/from/film.mkv', move: true, goesOn: static fn (int $copied): bool => $copied === 0));

        $this->assertNothingChanged('film.mkv');
    }

    /**
     * @return iterable<string, array{\Closure(string): mixed, string}> what happens to the file after its first chunk
     */
    public static function accidents(): iterable
    {
        yield 'it gets shorter' => [static fn (string $file): bool => ftruncate(fopen($file, 'r+b'), 100), 'The server could not do it: the reason is in the log of the site.'];
        yield 'it gets longer' => [static fn (string $file) => file_put_contents($file, 'more', FILE_APPEND), 'It changed while it was being copied.'];
        yield 'it is written again' => [static fn (string $file): bool => touch($file, 1_700_000_000), 'It changed while it was being copied.'];
        yield 'another one takes its place' => [static function (string $file): void {
            copy($file, "$file.new");
            touch("$file.new", filemtime($file));
            rename("$file.new", $file);
        }, 'It changed while it was being copied.'];
    }

    #[DataProvider('accidents')]
    public function testAFileThatChangesInTheMiddle(\Closure $accident, string $reason): void
    {
        $this->largeFile();

        self::assertSame($reason, $this->refusal('/from/film.mkv', move: true, goesOn: function (int $copied) use ($accident): bool {
            if ($copied === self::CHUNK) {
                $accident($this->root . '/from/film.mkv');
            }

            return true;
        }));

        $this->assertNothingChanged('film.mkv');
    }

    public function testTheDestinationIsDeletedInTheMiddle(): void
    {
        self::assertSame('The server could not do it: the reason is in the log of the site.', $this->refusal('/from/note.txt', move: true, goesOn: function (): bool {
            $this->fs->remove($this->root . '/to');

            return true;
        }));

        self::assertSame('note', file_get_contents($this->root . '/from/note.txt'));
        self::assertDirectoryDoesNotExist($this->root . '/to');
    }

    /**
     * Nothing can find the temporary file any more, so it must not hold the room of a film.
     */
    public function testTheDestinationIsRenamedInTheMiddle(): void
    {
        $this->largeFile();

        self::assertSame('The server could not do it: the reason is in the log of the site.', $this->refusal('/from/film.mkv', move: true, goesOn: function (int $copied): bool {
            if ($copied === self::CHUNK) {
                rename($this->root . '/to', $this->root . '/renamed');
            }

            return true;
        }));

        clearstatcache();
        self::assertSame(0, filesize(str_replace('/to/', '/renamed/', $this->temporary())));
        self::assertFileExists($this->root . '/from/film.mkv');
        self::assertDirectoryDoesNotExist($this->root . '/to');
    }

    /**
     * The copy has its name, and the disk still writes it.
     */
    public function testAnOriginalThatChangesBeforeItIsDeleted(): void
    {
        // The lock of the name is released right after the rename
        $store = new class extends InMemoryStore {
            public ?\Closure $onRelease = null;

            public function delete(Key $key): void
            {
                parent::delete($key);
                ($this->onRelease)();
            }
        };
        $this->mover = new FileMover(new LockFactory($store), $this->openedFiles, $this->tags->service(), $this->logger);

        $store->onRelease = fn () => file_put_contents($this->root . '/from/note.txt', 'a new text');
        self::assertSame('It was copied, but the original has changed meanwhile: it was not deleted.', $this->refusal('/from/note.txt', move: true));
        self::assertSame('a new text', file_get_contents($this->root . '/from/note.txt'));
        self::assertSame('note', file_get_contents($this->root . '/to/note.txt'));

        // Somebody else deletes it: the copy is the only one left
        $this->fs->remove($this->root . '/to/note.txt');
        $store->onRelease = fn () => unlink($this->root . '/from/note.txt');
        self::assertTrue($this->copy('/from/note.txt', move: true));
        self::assertSame('a new text', file_get_contents($this->root . '/to/note.txt'));

        // Somebody else deletes the copy: the original is the only one left
        $this->fs->dumpFile($this->root . '/from/other.txt', 'other');
        $store->onRelease = fn () => unlink($this->root . '/to/other.txt');
        self::assertSame('The copy was deleted meanwhile: the original was not.', $this->refusal('/from/other.txt', move: true));
        self::assertSame('other', file_get_contents($this->root . '/from/other.txt'));
    }

    public function testAMoveIsDoneAlsoWhenTheDatabaseFails(): void
    {
        $openedFiles = new class extends InMemoryOpenedFileRepository {
            public function move(string $fileManager, string $from, string $to): void
            {
                throw new \RuntimeException('MySQL server has gone away');
            }
        };
        $this->fs->dumpFile($this->root . '/from/other.txt', 'other');
        $this->mover = new FileMover(new LockFactory(new InMemoryStore()), $openedFiles, $this->tags->service(), $this->logger);

        self::assertTrue($this->copy('/from/note.txt', move: true));
        self::assertSame('/to/other.txt', $this->mover->rename(new FileManagerRoot($this->root), 'videos', '/from/other.txt', '/to'));

        self::assertSame(['.', '..'], scandir($this->root . '/from'));
        self::assertSame(['.', '..', 'note.txt', 'other.txt'], scandir($this->root . '/to'));
        self::assertSame(['warning', 'warning'], array_column($this->logger->cleanLogs(), 0));
    }

    public function testANameTakenInTheMiddle(): void
    {
        $take = function (): bool {
            $this->fs->dumpFile($this->root . '/to/note.txt', 'of someone else');

            return true;
        };

        self::assertSame('A file with this name already exists in destination!', $this->refusal('/from/note.txt', move: true, goesOn: $take));
        self::assertSame('note', file_get_contents($this->root . '/from/note.txt'));
        self::assertSame(['.', '..', 'note.txt'], scandir($this->root . '/to'));

        self::assertTrue($this->copy('/from/note.txt', goesOn: $take));
        self::assertSame('of someone else', file_get_contents($this->root . '/to/note.txt'));
        self::assertSame('note', file_get_contents($this->root . '/to/note (1).txt'));
    }

    public function testANameInUseIsNeverFollowedOrReplacedWhateverUsesIt(): void
    {
        symlink($this->root . '/from/created.txt', $this->root . '/to/note.txt');
        $this->fs->mkdir($this->root . '/to/note (1).txt');
        $this->fs->dumpFile($this->root . '/from/no extension', 'x');
        $this->fs->dumpFile($this->root . '/to/no extension', 'y');

        self::assertSame('A file with this name already exists in destination!', $this->refusal('/from/note.txt', move: true, goesOn: static function (): never {
            self::fail('It was copied for nothing.');
        }));
        self::assertTrue($this->copy('/from/note.txt'));
        self::assertTrue($this->copy('/from/no extension'));

        self::assertSame('note', file_get_contents($this->root . '/to/note (2).txt'));
        self::assertSame('x', file_get_contents($this->root . '/to/no extension (1)'));
        self::assertTrue(is_link($this->root . '/to/note.txt'));
        self::assertFileDoesNotExist($this->root . '/from/created.txt');
    }

    public function testWhatIsCheckedAgainByTheWorker(): void
    {
        $outside = $this->root . '-outside';
        $this->fs->dumpFile($outside . '/secret.txt', 'secret');
        try {
            // Since the request, the folders have become links that lead outside
            symlink($outside, $this->root . '/link');

            self::assertSame('File or folder not found!', $this->refusal('/link/secret.txt'));
            self::assertSame('File or folder not found!', $this->refusal('/from/note.txt', to: '/link', move: true));
            self::assertSame(['.', '..', 'secret.txt'], scandir($outside));
        } finally {
            $this->fs->remove($outside);
        }
        self::assertSame('It is no longer there, or the server cannot read it.', $this->refusal('/from/gone.txt'));
        self::assertSame('It is no longer there, or the server cannot read it.', $this->refusal('/from'));
        self::assertSame('Folder not found!', $this->refusal('/from/note.txt', to: '/gone'));
        self::assertSame('note', file_get_contents($this->root . '/from/note.txt'));
    }

    public function testADiskThatIsNotMounted(): void
    {
        try {
            $this->mover->copy($this->paste('/from/note.txt', folder: $this->root . '/unmounted'), '/from/note.txt', static fn (): bool => true);
            self::fail('It was copied.');
        } catch (FileManagerException $e) {
            self::assertSame(503, $e->getStatusCode());
        }
        self::assertDirectoryDoesNotExist($this->root . '/unmounted');
    }

    /**
     * The folder is still there: it is the one where the disk was mounted, on the disk of the system. Only the number of
     * the disk is simulated.
     */
    public function testADestinationWhoseDiskIsNotMountedAnyMore(): void
    {
        $paste = $this->paste('/from/note.txt', move: true, disk: stat($this->root)['dev'] + 1);
        try {
            $this->mover->copy($paste, '/from/note.txt', static fn (): bool => true);
            self::fail('It was moved.');
        } catch (FileManagerException $e) {
            self::assertSame(503, $e->getStatusCode(), 'The files after it are not tried');
        }
        $this->assertNothingChanged('note.txt');
    }

    public function testAnOriginalThatCannotBeDeletedStays(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root deletes in every folder.');
        }
        chmod($this->root . '/from', 0555);

        self::assertSame('It was copied, but the server cannot delete the original.', $this->refusal('/from/note.txt', move: true));
        self::assertSame('note', file_get_contents($this->root . '/from/note.txt'));
        self::assertSame('note', file_get_contents($this->root . '/to/note.txt'));
    }

    public function testMovingALinkLeavesTheFileItLeadsTo(): void
    {
        symlink($this->root . '/from/note.txt', $this->root . '/from/link.txt');

        self::assertTrue($this->copy('/from/link.txt', move: true));

        self::assertFalse(is_link($this->root . '/from/link.txt'));
        self::assertFalse(is_link($this->root . '/to/link.txt'));
        self::assertSame('note', file_get_contents($this->root . '/to/link.txt'));
        self::assertSame('note', file_get_contents($this->root . '/from/note.txt'));
    }

    public function testWhatAKilledWorkerLeft(): void
    {
        $this->fs->dumpFile($this->temporary(), 'half of a file');
        $this->fs->dumpFile(dirname($this->temporary()) . '/' . str_repeat('a', 32), 'of an upload');

        $this->mover->clean($this->paste('/from/note.txt'));
        self::assertSame(['.', '..', str_repeat('a', 32)], scandir(dirname($this->temporary())));

        // Nothing was left
        $this->mover->clean($this->paste('/from/note.txt'));
        $this->mover->clean($this->paste('/from/note.txt', to: '/gone'));
        self::assertDirectoryDoesNotExist($this->root . '/gone');
    }

    /**
     * With two real ones, below the only folder that has both: the root of the file manager is "/".
     */
    public function testAMoveBetweenTwoDisks(): void
    {
        $other = '/dev/shm/core-file-mover-' . bin2hex(random_bytes(4));
        if (!@mkdir($other)) {
            self::markTestSkipped('/dev/shm is not there.');
        }
        try {
            $root = new FileManagerRoot('/');
            if (stat($other)['dev'] === stat($this->root)['dev']) {
                self::markTestSkipped('/dev/shm is on the disk of the temporary files.');
            }
            self::assertTrue($this->mover->isOnTheDiskOf($root, $this->root . '/from/note.txt', $this->root . '/to'));
            self::assertFalse($this->mover->isOnTheDiskOf($root, $this->root . '/from/note.txt', $other));
            // A link is on the disk it is in, wherever it leads to
            symlink($this->root . '/from/note.txt', $other . '/link.txt');
            self::assertTrue($this->mover->isOnTheDiskOf($root, $other . '/link.txt', $other));

            $paste = $this->paste($this->root . '/from/note.txt', to: $other, move: true, folder: '/', disk: stat($other)['dev']);
            self::assertTrue($this->mover->copy($paste, $this->root . '/from/note.txt', static fn (): bool => true));

            self::assertSame('note', file_get_contents($other . '/note.txt'));
            self::assertSame(['.', '..', 'link.txt', 'note.txt'], scandir($other));
            self::assertFileDoesNotExist($this->root . '/from/note.txt');
        } finally {
            $this->fs->remove($other);
        }
    }

    public function testARenameTakesTurnsWithTheOthers(): void
    {
        $root = new FileManagerRoot($this->root);
        $this->openedFiles->savePosition(self::user(), 'videos', '/from/note.txt', 10, 100);
        $this->fs->dumpFile($this->root . '/to/taken.txt', 'of someone else');
        $this->fs->dumpFile($this->root . '/from/taken.txt', 'taken');

        self::assertSame('/to/note.txt', $this->mover->rename($root, 'videos', '/from/note.txt', '/to'));
        self::assertSame(['/to/note.txt'], array_column($this->openedFiles->rows, 'path'));
        self::assertSame('/to/note.txt', $this->mover->rename($root, 'videos', '/to/note.txt', '/to'), 'It is there already');
        try {
            $this->mover->rename($root, 'videos', '/from/taken.txt', '/to');
            self::fail('It took the place of another file.');
        } catch (FileManagerException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertSame('of someone else', file_get_contents($this->root . '/to/taken.txt'));
        self::assertSame('taken', file_get_contents($this->root . '/from/taken.txt'));
    }

    /**
     * @return int its size: two chunks and a bit, with a hole that takes no room on the disk
     */
    private function largeFile(): int
    {
        $file = fopen($this->root . '/from/film.mkv', 'wb');
        fseek($file, 2 * self::CHUNK);
        fwrite($file, 'the end');
        fclose($file);

        return 2 * self::CHUNK + 7;
    }

    private function paste(string $path, string $to = '/to', bool $move = false, ?string $folder = null, ?int $disk = null): PasteFilesMessage
    {
        return new PasteFilesMessage(self::ID, ActivitySite::Videos, null, '/files', $folder ?? $this->root, 'videos', $move, [$path => 0], $to, $disk ?? stat($this->root)['dev']);
    }

    /**
     * @param (\Closure(int): bool)|null $goesOn
     */
    private function copy(string $path, string $to = '/to', bool $move = false, ?\Closure $goesOn = null): bool
    {
        return $this->mover->copy($this->paste($path, $to, $move), $path, $goesOn ?? static fn (): bool => true);
    }

    /**
     * @param (\Closure(int): bool)|null $goesOn
     */
    private function refusal(string $path, string $to = '/to', bool $move = false, ?\Closure $goesOn = null): string
    {
        try {
            $this->copy($path, $to, $move, $goesOn);
        } catch (FileManagerException $e) {
            self::assertStringNotContainsString($this->root, $e->getMessage(), 'It is shown in the panel');

            return $e->getMessage();
        }
        self::fail('It was copied.');
    }

    private function assertNothingChanged(string $name): void
    {
        self::assertFileExists($this->root . '/from/' . $name);
        self::assertSame(['.', '..'], scandir($this->root . '/to'));
    }

    private function temporary(): string
    {
        return $this->root . '/to/.fm-uploads/' . str_replace('-', '', self::ID);
    }

    private static function user(): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);

        return $user;
    }
}
