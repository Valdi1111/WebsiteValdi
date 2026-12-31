<?php

namespace App\Tests\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\ExtractArchiveMessage;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Model\FileManager\FileManagerRoot;
use App\CoreBundle\Service\FileManager\ArchiveExtractor;
use App\CoreBundle\Service\FileManager\FileMover;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * A .zip file extracted next to it: where its content goes, what is refused, and that an extraction which does not come
 * to its end leaves nothing.
 */
class ArchiveExtractorTest extends TestCase
{
    private const string ID = '0b7a3f0e-5f0c-4a55-9d0a-3d0f6a1c2b11';
    private const int MB = 1024 ** 2;
    private const string DAMAGED = 'It is damaged: "%s" is not as the archive describes it.';

    private string $root;
    private Filesystem $fs;
    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir() . '/core-archive-extractor-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->root . '/to');
        $this->logger = new BufferingLogger();
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        $this->fs->remove($this->root);
    }

    public function testTheContentGoesInAFolderWithTheNameOfTheArchive(): void
    {
        $this->archive('Saga Vol. 1.zip', ['a.txt' => 'one', 'Sub/Deep/b.txt' => 'two', 'zero.txt' => '', 'Empty/' => null, '__MACOSX/._a.txt' => 'of the Mac']);

        self::assertSame('/to/Saga Vol. 1', $this->extract('Saga Vol. 1.zip'));

        self::assertSame(['Saga Vol. 1', 'Saga Vol. 1.zip'], $this->names('/to'));
        self::assertSame(['Empty', 'Sub', 'a.txt', 'zero.txt'], $this->names('/to/Saga Vol. 1'));
        self::assertSame(['one', 'two', ''], array_map(fn (string $name): string => file_get_contents($this->root . '/to/Saga Vol. 1/' . $name), ['a.txt', 'Sub/Deep/b.txt', 'zero.txt']));
        self::assertSame(['to'], $this->names('/'), 'Nothing is left of the temporary folder');
    }

    public function testTheContentHasTheRightsOfTheSharedFolders(): void
    {
        // As the folders of the server and its worker have them
        chmod($this->root, 02775);
        $umask = umask(0002);
        try {
            $this->archive('a.zip', ['a.txt' => 'one', 'Sub/b.txt' => 'two', 'Empty/' => null]);
            $this->extract('a.zip');
        } finally {
            umask($umask);
        }

        foreach (['a' => '2775', 'a/Sub' => '2775', 'a/Empty' => '2775', 'a/a.txt' => '0664', 'a/Sub/b.txt' => '0664'] as $path => $mode) {
            self::assertSame($mode, substr(sprintf('%o', fileperms($this->root . '/to/' . $path)), -4), $path);
        }
    }

    public function testOneFolderOrOneFileGoesThereDirectly(): void
    {
        $this->archive('download.zip', ['Saga/' => null, 'Saga/Vol 1.epub' => 'one', 'Saga/Vol 2.epub' => 'two', '__MACOSX/Saga/._Vol 1.epub' => 'of the Mac']);
        self::assertSame('/to/Saga', $this->extract('download.zip'));
        self::assertSame(['Vol 1.epub', 'Vol 2.epub'], $this->names('/to/Saga'));

        $this->archive('film.zip', ['film.mkv' => 'film']);
        self::assertSame('/to', $this->extract('film.zip'), 'There is no new folder to open');
        self::assertSame('film', file_get_contents($this->root . '/to/film.mkv'));

        self::assertSame(['Saga', 'download.zip', 'film.mkv', 'film.zip'], $this->names('/to'));
        self::assertSame(['to'], $this->names('/'));
    }

    public function testANameInUseGetsANumber(): void
    {
        $this->fs->dumpFile($this->root . '/to/Saga Vol. 1/a.txt', 'of someone else');
        // A link that leads nowhere has its name too
        symlink($this->root . '/nothing', $this->root . '/to/Saga Vol. 1 (1)');
        $this->archive('Saga Vol. 1.zip', ['a.txt' => 'one', 'b.txt' => 'two']);
        self::assertSame('/to/Saga Vol. 1 (2)', $this->extract('Saga Vol. 1.zip'));
        self::assertSame('one', file_get_contents($this->root . '/to/Saga Vol. 1 (2)/a.txt'));

        $this->archive('folder.zip', ['Saga Vol. 1/a.txt' => 'one']);
        self::assertSame('/to/Saga Vol. 1 (3)', $this->extract('folder.zip'));

        $this->fs->dumpFile($this->root . '/to/note.txt', 'of someone else');
        $this->archive('file.zip', ['note.txt' => 'note']);
        self::assertSame('/to', $this->extract('file.zip'));
        self::assertSame('note', file_get_contents($this->root . '/to/note (1).txt'));

        self::assertSame(['of someone else', 'of someone else'], [file_get_contents($this->root . '/to/Saga Vol. 1/a.txt'), file_get_contents($this->root . '/to/note.txt')]);
        self::assertSame(['a.txt'], $this->names('/to/Saga Vol. 1'));
        self::assertFileDoesNotExist($this->root . '/nothing');
    }

    public function testAnArchiveInTheRootOfTheFileManager(): void
    {
        $this->archive('Saga.zip', ['a.txt' => 'one', 'b.txt' => 'two'], '');

        self::assertSame('/Saga', $this->extract('Saga.zip', folder: ''));
        self::assertSame(['Saga', 'Saga.zip', 'to'], $this->names('/'));
    }

    /**
     * As the ones made by "tar -a -cf a.zip ." of Windows and macOS.
     */
    public function testTheNamesThatStartFromTheCurrentFolder(): void
    {
        $this->archive('a.zip', ['./' => null, './a.txt' => 'one', './Sub/' => null, './Sub/./b.txt' => 'two', './__MACOSX/._a.txt' => 'of the Mac']);

        self::assertSame('/to/a', $this->extract('a.zip'));

        self::assertSame([['Sub', 'a.txt'], ['b.txt']], [$this->names('/to/a'), $this->names('/to/a/Sub')]);
    }

    /**
     * What is left of the name without ".zip" would lead to another folder, or to one that the file manager hides.
     */
    #[TestWith(['.zip'])]
    #[TestWith(['..zip'])]
    #[TestWith(['...zip'])]
    #[TestWith(['.fm-uploads.zip'])]
    public function testANameThatIsNotTheOneOfAFolder(string $archive): void
    {
        $this->archive($archive, ['one.txt' => 'one', 'two.txt' => 'two']);

        self::assertSame(sprintf('A folder cannot have its name, "%s".', substr($archive, 0, -4)), $this->refusal($archive));

        self::assertSame([[$archive], ['to']], [$this->names('/to'), $this->names('/')]);

        // Its own name does not matter when it holds one file or one folder
        $this->archive($archive, ['one.txt' => 'one'], change: static fn (\ZipArchive $zip) => $zip->deleteName('two.txt'));
        self::assertSame('/to', $this->extract($archive));
        self::assertFileExists($this->root . '/to/one.txt');
    }

    /**
     * PHP reads a size of 2^63 bytes or more as a negative number.
     */
    public function testASizeThatIsNotPossible(): void
    {
        $content = str_repeat('a', 5000);
        $zip64 = pack('vvPP', 1, 16, -1, 5000);
        $file = pack('vvvvvVVVvv', 45, 0, 0, 0, 0x5C21, crc32($content), 5000, 0xFFFFFFFF, 5, strlen($zip64));
        $local = "PK\x03\x04" . $file . 'a.bin' . $zip64 . $content;
        $central = "PK\x01\x02" . pack('v', 45) . pack('vvvvvVVVvv', 45, 0, 0, 0, 0x5C21, crc32($content), 0xFFFFFFFF, 0xFFFFFFFF, 5, strlen($zip64)) . pack('vvvVV', 0, 0, 0, 0, 0) . 'a.bin' . $zip64;
        $this->fs->dumpFile($this->root . '/to/a.zip', $local . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, strlen($central), strlen($local), 0));

        self::assertStringContainsString('"a.bin"', $this->refusal('a.zip', static function (): never {
            self::fail('It was extracted.');
        }));
        self::assertSame([['a.zip'], ['to']], [$this->names('/to'), $this->names('/')]);
    }

    /**
     * As on a disk that takes no file of more than 4 GB: the archive is good, and only the log can say what happened.
     */
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testAFileThatCannotBeWritten(): void
    {
        $this->archive('a.zip', ['large.bin' => random_bytes(self::MB)]);
        ['soft filesize' => $soft, 'hard filesize' => $hard] = posix_getrlimit();
        $limits = array_map(static fn (int|string $limit): int => $limit === 'unlimited' ? \POSIX_RLIMIT_INFINITY : (int) $limit, [$soft, $hard]);
        pcntl_signal(\SIGXFSZ, \SIG_IGN);
        posix_setrlimit(\POSIX_RLIMIT_FSIZE, 100_000, $limits[1]);
        try {
            $reason = $this->refusal('a.zip');
        } finally {
            posix_setrlimit(\POSIX_RLIMIT_FSIZE, ...$limits);
            pcntl_signal(\SIGXFSZ, \SIG_DFL);
        }

        self::assertSame('The server could not do it: the reason is in the log of the site.', $reason);
        self::assertStringContainsString('Write of', $this->logger->cleanLogs()[0][2]['error']);
        self::assertSame([['a.zip'], ['to']], [$this->names('/to'), $this->names('/')]);
    }

    /**
     * The archives of Windows before UTF-8 have the names in the alphabet of DOS.
     */
    public function testTheAlphabetsOfTheNames(): void
    {
        $file = $this->archive('names.zip', ['perch_.txt' => 'one', '日本.txt' => 'two']);
        file_put_contents($file, str_replace('perch_.txt', "perch\x82.txt", file_get_contents($file)));

        $this->extract('names.zip');

        self::assertSame(['perché.txt', '日本.txt'], $this->names('/to/names'));
    }

    /**
     * @return iterable<string, array{\Closure(self): mixed, string}>
     */
    public static function refusedArchives(): iterable
    {
        $names = ['../x.txt', 'a/../../x.txt', 'a\\x.txt', '.fm-uploads/x.txt', "tab\t.txt", str_repeat('x', 256), '..' . '/'];
        foreach ($names as $name) {
            yield 'the name ' . json_encode($name) => [
                static fn (self $test) => $test->archive('a.zip', ['fine.txt' => 'fine', $name => str_ends_with($name, '/') ? null : 'x']),
                sprintf('It holds a name that the file manager does not accept: "%s".', $name),
            ];
        }
        yield 'a symbolic link' => [static fn (self $test) => $test->archive('a.zip', ['link' => '/etc/passwd'], change: static function (\ZipArchive $zip): void {
            $zip->setExternalAttributesName('link', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }), 'It holds a symbolic link: "link".'];
        yield 'a password' => [static fn (self $test) => $test->archive('a.zip', ['fine.txt' => 'fine', 'secret.txt' => 'secret'], change: static function (\ZipArchive $zip): void {
            $zip->setEncryptionName('secret.txt', \ZipArchive::EM_AES_256, 'password');
        }), 'It is protected by a password.'];
        yield 'the same name twice' => [static function (self $test): void {
            $file = $test->archive('a.zip', ['one.txt' => 'one', 'two.txt' => 'two']);
            file_put_contents($file, str_replace('two.txt', 'one.txt', file_get_contents($file)));
        }, 'It holds "one.txt" twice.'];
        yield 'nothing' => [static fn (self $test) => $test->archive('a.zip', ['__MACOSX/._a.txt' => 'of the Mac']), 'It is empty.'];

        $change = static function (self $test, \Closure $change): void {
            // The content is as it is in the archive, so that it can be found there
            $file = $test->archive('a.zip', ['fine.txt' => 'fine', 'long.txt' => str_repeat('hello ', 1000)], change: static function (\ZipArchive $zip): void {
                $zip->setCompressionName('long.txt', \ZipArchive::CM_STORE);
            });
            file_put_contents($file, $change(file_get_contents($file)));
        };
        yield 'a byte that changed' => [static fn (self $test) => $change($test, static fn (string $zip): string => str_replace('hello hello', 'hello jello', $zip)), sprintf(self::DAMAGED, 'long.txt')];
        yield 'a file larger than it says' => [static fn (self $test) => $change($test, static fn (string $zip): string => str_replace(pack('V', 6000), pack('V', 100), $zip)), sprintf(self::DAMAGED, 'long.txt')];
        yield 'a file smaller than it says' => [static fn (self $test) => $change($test, static fn (string $zip): string => str_replace(pack('VV', 6000, 6000), pack('VV', 6000, 7000), $zip)), sprintf(self::DAMAGED, 'long.txt')];
        yield 'a compression that the server does not know' => [static fn (self $test) => $change($test, static function (string $zip): string {
            // The method of the last file, in the two places where it is written
            $zip[strrpos($zip, "PK\x03\x04") + 8] = $zip[strrpos($zip, "PK\x01\x02") + 10] = chr(97);

            return $zip;
        }), '"long.txt" cannot be read: Compression method not supported.'];
        yield 'its end is missing' => [static fn (self $test) => $change($test, static fn (string $zip): string => substr($zip, 0, 3000)), 'It is damaged, or it is not a zip archive.'];
        yield 'another kind of file' => [static fn (self $test) => $test->fs->dumpFile($test->root . '/to/a.zip', 'plain text'), 'It is damaged, or it is not a zip archive.'];
        yield 'an empty file' => [static fn (self $test) => $test->fs->dumpFile($test->root . '/to/a.zip', ''), 'It is damaged, or it is not a zip archive.'];
        yield 'no file' => [static fn (self $test) => null, 'It is no longer there, or the server cannot read it.'];
    }

    /**
     * @param \Closure(self): mixed $make
     */
    #[DataProvider('refusedArchives')]
    public function testARefusedArchiveLeavesNothing(\Closure $make, string $reason): void
    {
        $make($this);
        $before = $this->names('/to');

        self::assertSame($reason, $this->refusal('a.zip'));

        self::assertSame([$before, ['to']], [$this->names('/to'), $this->names('/')]);
        self::assertSame([], $this->logger->cleanLogs());
    }

    public function testAnArchiveLargerThanTheFreeSpaceIsRefusedBeforeItIsExtracted(): void
    {
        $this->archive('a.zip', ['one.txt' => str_repeat('a', 5000), 'two.txt' => str_repeat('b', 3000)]);
        $mover = new class(new LockFactory(new InMemoryStore()), new InMemoryOpenedFileRepository(), new InMemoryFileTagRepository()->service(), $this->logger) extends FileMover {
            public function checkRoom(FileManagerRoot $root, string $folder, int $size): void
            {
                throw FileManagerException::conflict("No room for $size bytes in $folder.");
            }
        };

        self::assertSame('No room for 8000 bytes in /to.', $this->refusal('a.zip', static function (): never {
            self::fail('It was extracted.');
        }, $mover));
        self::assertSame(['to'], $this->names('/'));
    }

    public function testALargeFileGoesInChunksOutOfSight(): void
    {
        $this->archive('a.zip', ['small.txt' => 'small', 'large.bin' => str_repeat("\0", 40 * self::MB)]);
        $steps = [];

        $this->extract('a.zip', function (int $written, int $total) use (&$steps): bool {
            $steps[] = [$written, $total];
            self::assertSame(['a.zip'], $this->names('/to'));
            self::assertDirectoryExists($this->temporary());

            return true;
        });

        $total = 40 * self::MB + 5;
        self::assertSame([[0, $total], [5, $total], [32 * self::MB + 5, $total]], $steps);
        self::assertSame(40 * self::MB, filesize($this->root . '/to/a/large.bin'));
    }

    public function testStoppedInTheMiddle(): void
    {
        $this->archive('a.zip', ['one.txt' => 'one', 'two.txt' => 'two']);

        self::assertNull($this->extract('a.zip', static fn (int $written): bool => $written === 0));

        self::assertSame([['a.zip'], ['to']], [$this->names('/to'), $this->names('/')]);
    }

    /**
     * Flysystem makes the folders that are missing: the content would be in a new folder with the old name.
     */
    public function testTheFolderOfTheArchiveIsRenamedMeanwhile(): void
    {
        $this->archive('a.zip', ['one.txt' => 'one', 'two.txt' => 'two']);

        self::assertSame('The folder "/to" is no longer there.', $this->refusal('a.zip', function (int $written): bool {
            if ($written === 0) {
                rename($this->root . '/to', $this->root . '/renamed');
            }

            return true;
        }));

        self::assertSame([['renamed'], ['a.zip']], [$this->names('/'), $this->names('/renamed')]);
    }

    /**
     * As when its disk goes away: the folder where it was mounted is still there, on the disk of the system.
     */
    public function testATemporaryFolderThatIsGoneIsNotMadeAgain(): void
    {
        $this->archive('a.zip', ['one.txt' => 'one', 'Sub/two.txt' => 'two']);

        self::assertSame('The server could not do it: the reason is in the log of the site.', $this->refusal('a.zip', function (): bool {
            $this->fs->remove($this->root . '/.fm-uploads');

            return true;
        }));

        self::assertSame([['a.zip'], ['to']], [$this->names('/to'), $this->names('/')]);
        self::assertSame(['error'], array_column($this->logger->cleanLogs(), 0));
    }

    public function testADiskThatIsNotMounted(): void
    {
        try {
            $this->extractor()->extract(new ExtractArchiveMessage(self::ID, ActivitySite::Videos, null, '/files', $this->root . '/unmounted', '/to/a.zip'), static fn (): bool => true);
            self::fail('It was extracted.');
        } catch (FileManagerException $e) {
            self::assertSame(503, $e->getStatusCode());
        }
        self::assertDirectoryDoesNotExist($this->root . '/unmounted');
    }

    public function testWhatAKilledWorkerLeft(): void
    {
        $upload = $this->root . '/.fm-uploads/' . str_repeat('a', 32);
        $this->fs->dumpFile($upload, 'of an upload');
        $this->fs->dumpFile($this->temporary() . '/Sub/a.txt', 'half');

        $this->extractor()->clean($this->message('a.zip'));
        self::assertSame([str_repeat('a', 32)], $this->names('/.fm-uploads'));

        // Nothing was left, or the folder of the archive is gone too
        $this->fs->remove([$upload, $this->root . '/to']);
        $this->extractor()->clean($this->message('a.zip'));
        self::assertSame([], $this->names('/'));
    }

    /**
     * @param array<string, string|null>  $entries the content of the files by their name, null for a folder ("Saga/")
     * @param (\Closure(\ZipArchive): void)|null $change
     */
    private function archive(string $name, array $entries, string $folder = '/to', ?\Closure $change = null): string
    {
        $file = "$this->root$folder/$name";
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        foreach ($entries as $path => $content) {
            $content === null ? $zip->addEmptyDir($path) : $zip->addFromString($path, $content);
        }
        ($change ?? static fn () => null)($zip);
        $zip->close();

        return $file;
    }

    private function message(string $archive, string $folder = '/to'): ExtractArchiveMessage
    {
        return new ExtractArchiveMessage(self::ID, ActivitySite::Videos, null, '/files', $this->root, "$folder/$archive");
    }

    private function extractor(?FileMover $mover = null): ArchiveExtractor
    {
        return new ArchiveExtractor($mover ?? new FileMover(new LockFactory(new InMemoryStore()), new InMemoryOpenedFileRepository(), new InMemoryFileTagRepository()->service(), $this->logger), $this->logger);
    }

    /**
     * @param (\Closure(int, int): bool)|null $goesOn
     */
    private function extract(string $archive, ?\Closure $goesOn = null, ?FileMover $mover = null, string $folder = '/to'): ?string
    {
        return $this->extractor($mover)->extract($this->message($archive, $folder), $goesOn ?? static fn (): bool => true);
    }

    /**
     * @param (\Closure(int, int): bool)|null $goesOn
     */
    private function refusal(string $archive, ?\Closure $goesOn = null, ?FileMover $mover = null): string
    {
        try {
            $this->extract($archive, $goesOn, $mover);
        } catch (FileManagerException $e) {
            self::assertStringNotContainsString($this->root, $e->getMessage());

            return $e->getMessage();
        }
        self::fail('It was extracted.');
    }

    private function temporary(): string
    {
        return $this->root . '/.fm-uploads/' . str_replace('-', '', self::ID);
    }

    /**
     * @return list<string>
     */
    private function names(string $folder): array
    {
        clearstatcache();

        return array_values(array_diff(scandir($this->root . $folder), ['.', '..']));
    }
}
