<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Service\FileManager\FileTags;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The files uploaded in parts, on the videos host. The paths, the names and the roles of the uploads are tried with the
 * ones of the other actions, by FileManagerConfinementTest.
 */
class FileManagerUploadTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ENV = 'VIDEOS_BASE_FOLDER';
    private const string UPLOAD = '0123456789abcdef0123456789abcdef';
    private const string TEMPORARY = '/.fm-uploads/' . self::UPLOAD;

    private string $tempDir;
    private string $root;
    private Filesystem $fs;
    private KernelBrowser $client;

    /** @var array{server: mixed, env: mixed} */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/file-manager-upload-' . bin2hex(random_bytes(4));
        $this->root = $this->tempDir . '/root';
        $this->fs->mkdir($this->root . '/dir');
        $this->previousEnv = ['server' => $_SERVER[self::ENV] ?? null, 'env' => $_ENV[self::ENV] ?? null];
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $this->root;

        $this->client = $this->createClientWithoutDatabase();
        static::getContainer()->set(FileTags::class, new InMemoryFileTagRepository()->service());
        $this->logIn($this->client, $this->createUser(['ROLE_USER', 'ROLE_USER_VIDEOS', 'ROLE_ADMIN_VIDEOS']));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->fs->remove($this->tempDir);
        foreach (['server' => '_SERVER', 'env' => '_ENV'] as $key => $global) {
            if ($this->previousEnv[$key] === null) {
                unset($GLOBALS[$global][self::ENV]);
            } else {
                $GLOBALS[$global][self::ENV] = $this->previousEnv[$key];
            }
        }
    }

    /**
     * @param array<string, string|int> $values
     */
    private function send(string $route, array $values, ?string $content = null, string $folder = '/dir'): int
    {
        $files = [];
        if ($content !== null) {
            $source = $this->tempDir . '/part-' . bin2hex(random_bytes(4));
            $this->fs->dumpFile($source, $content);
            $files['file'] = new UploadedFile($source, 'blob', 'application/octet-stream', null, true);
        }
        $this->client->request('POST', self::url('videos.domain_name', '/api/files' . $route . '?id=' . $folder), $values, $files);

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @param array<string, string|int> $values
     */
    private function sendPart(int $offset, ?string $content, int $size = 9, array $values = [], string $folder = '/dir'): int
    {
        return $this->send('/upload-part', ['upload' => self::UPLOAD, 'original_path' => 'film.mkv', 'offset' => $offset, 'size' => $size, ...$values], $content, $folder);
    }

    /**
     * @return list<string> the ids of a listing
     */
    private function get(string $route, string $id): array
    {
        $this->client->request('GET', self::url('videos.domain_name', '/api/files' . $route), ['id' => $id, 'q' => '0123']);
        self::assertResponseIsSuccessful();
        $answer = self::jsonResponse($this->client);

        return array_column($answer['entries'] ?? $answer, 'id');
    }

    public function testThePartsBecomeTheFileWithTheLastOne(): void
    {
        self::assertSame(200, $this->sendPart(0, 'one', values: ['original_path' => 'Saga/Season 1/film.mkv']));
        self::assertSame('one', file_get_contents($this->root . self::TEMPORARY));
        self::assertSame(200, $this->sendPart(3, 'two', values: ['original_path' => 'Saga/Season 1/film.mkv']));
        self::assertDirectoryDoesNotExist($this->root . '/dir/Saga');
        self::assertSame(200, $this->sendPart(6, 'end', values: ['original_path' => 'Saga/Season 1/film.mkv']));

        self::assertSame('onetwoend', file_get_contents($this->root . '/dir/Saga/Season 1/film.mkv'));
        self::assertSame('0664', substr(sprintf('%o', fileperms($this->root . '/dir/Saga/Season 1/film.mkv')), -4));
        self::assertSame(['.', '..', 'dir'], scandir($this->root));
    }

    public function testAFileOnItsWayIsNowhereInTheFileManager(): void
    {
        self::assertSame(200, $this->sendPart(0, 'one'));

        self::assertSame(['/dir/'], $this->get('/files', '/'));
        self::assertSame(['/dir/'], $this->get('/folders', '/'));
        self::assertSame([], $this->get('/search', '/'));
        foreach (['/files' => '/.fm-uploads', '/direct' => self::TEMPORARY] as $route => $id) {
            $this->client->request('GET', self::url('videos.domain_name', '/api/files' . $route), ['id' => $id]);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testAPartSentAgainTakesThePlaceOfTheFirstTry(): void
    {
        self::assertSame(200, $this->sendPart(0, 'one'));
        // The answer of this one was lost, and it was cut
        self::assertSame(200, $this->sendPart(3, 'tw'));
        self::assertSame(200, $this->sendPart(3, 'two'));
        self::assertSame(200, $this->sendPart(6, 'end'));
        self::assertSame('onetwoend', file_get_contents($this->root . '/dir/film.mkv'));

        // From the first part too
        $this->fs->remove($this->root . '/dir/film.mkv');
        self::assertSame(200, $this->sendPart(0, 'old old'));
        self::assertSame(200, $this->sendPart(0, 'one'));
        self::assertSame('one', file_get_contents($this->root . self::TEMPORARY));
    }

    public function testTheLastPartSentAgainFindsTheFileInItsPlace(): void
    {
        self::assertSame(200, $this->sendPart(0, 'one', size: 6));
        // The answer of the first one was lost
        self::assertSame(200, $this->sendPart(3, 'two', size: 6));
        self::assertSame(200, $this->sendPart(3, 'two', size: 6));
        self::assertSame('onetwo', file_get_contents($this->root . '/dir/film.mkv'));
        self::assertSame(['.', '..', 'dir'], scandir($this->root));

        // Not the end of that file, or not its last part
        self::assertSame(409, $this->sendPart(3, 'end', size: 6));
        self::assertSame(409, $this->sendPart(0, 'one', size: 6));
        self::assertSame('onetwo', file_get_contents($this->root . '/dir/film.mkv'));
    }

    public function testTheLastPartSentAgainWhileTheFirstTryEnds(): void
    {
        $this->fs->dumpFile($this->root . self::TEMPORARY, 'one');
        // The first try has the turn before, and puts the file in its place
        $store = new class($this->root . self::TEMPORARY, $this->root . '/dir/film.mkv') extends InMemoryStore {
            public function __construct(private readonly string $temporary, private readonly string $file)
            {
            }

            public function save(Key $key): void
            {
                rename($this->temporary, $this->file);
                parent::save($key);
            }
        };
        static::getContainer()->set('lock.default.factory', new LockFactory($store));

        self::assertSame(200, $this->sendPart(3, 'two', size: 6));
        self::assertSame('onetwo', file_get_contents($this->root . '/dir/film.mkv'));
    }

    public function testAPartWithoutTheOnesBeforeItIsRefused(): void
    {
        self::assertSame(409, $this->sendPart(3, 'two'));
        self::assertSame(200, $this->sendPart(0, 'one'));
        self::assertSame(409, $this->sendPart(6, 'end'));
        self::assertSame('one', file_get_contents($this->root . self::TEMPORARY));
        self::assertFileDoesNotExist($this->root . '/dir/film.mkv');
    }

    public function testANameTakenMeanwhileIsNotOverwritten(): void
    {
        self::assertSame(200, $this->sendPart(0, 'one', size: 6));
        $this->fs->dumpFile($this->root . '/dir/film.mkv', 'of someone else');

        self::assertSame(409, $this->sendPart(3, 'two', size: 6));
        self::assertSame('File already exists!', self::jsonResponse($this->client)['detail']);
        self::assertSame('of someone else', file_get_contents($this->root . '/dir/film.mkv'));

        // Also with the same size and the same end: this upload is not over
        $this->fs->dumpFile($this->root . '/dir/film.mkv', '???two');
        self::assertSame(409, $this->sendPart(3, 'two', size: 6));
        self::assertSame('???two', file_get_contents($this->root . '/dir/film.mkv'));
    }

    public function testTwoUploadsThatEndTogetherDoNotTakeTheSameName(): void
    {
        $file = $this->root . '/dir/film.mkv';
        // The other upload has the turn before: it takes the name when this one has already found it free
        $store = new class($file) extends InMemoryStore {
            public function __construct(private readonly string $file)
            {
            }

            public function save(Key $key): void
            {
                file_put_contents($this->file, 'of someone else');
                parent::save($key);
            }
        };
        static::getContainer()->set('lock.default.factory', new LockFactory($store));

        self::assertSame(409, $this->sendPart(0, 'one', size: 3));
        self::assertSame('File already exists!', self::jsonResponse($this->client)['detail']);
        self::assertSame('of someone else', file_get_contents($file));

        $this->fs->remove($file);
        self::assertSame(409, $this->send('/upload', ['original_path' => 'film.mkv'], 'one'));
        self::assertSame('of someone else', file_get_contents($file));
    }

    public function testACancelledUploadLeavesNothing(): void
    {
        self::assertSame(200, $this->sendPart(0, 'one'));
        self::assertSame(200, $this->send('/upload-cancel', ['upload' => self::UPLOAD, 'original_path' => 'film.mkv']));
        self::assertSame(['.', '..', 'dir'], scandir($this->root));

        // Nothing to cancel, or already over
        self::assertSame(200, $this->send('/upload-cancel', ['upload' => self::UPLOAD, 'original_path' => 'film.mkv']));
    }

    public function testTheUploadsAbandonedForADayAreRemovedAtTheNextOne(): void
    {
        $old = $this->root . '/.fm-uploads/' . str_repeat('a', 32);
        $recent = $this->root . '/.fm-uploads/' . str_repeat('b', 32);
        foreach (['/upload', '/upload-part'] as $route) {
            $this->fs->dumpFile($old, 'old');
            $this->fs->dumpFile($recent, 'recent');
            touch($old, time() - 86400 - 60);
            touch($recent, time() - 86400 + 60);

            self::assertSame(200, $this->send($route, ['upload' => self::UPLOAD, 'original_path' => trim($route, '/'), 'offset' => 0, 'size' => 3], 'one'));
            self::assertFileDoesNotExist($old);
            self::assertFileExists($recent);
        }
    }

    /**
     * The worker was killed while it extracted an archive.
     */
    public function testAnExtractionAbandonedForADayIsRemovedToo(): void
    {
        $old = $this->root . '/.fm-uploads/' . str_repeat('a', 32);
        $this->fs->dumpFile($old . '/Saga/Vol 1.epub', 'half');
        touch($old, time() - 86400 - 60);

        self::assertSame(200, $this->send('/upload', ['original_path' => 'film.mkv'], 'one'));
        self::assertDirectoryDoesNotExist($old);
        self::assertSame(['.', '..', 'film.mkv'], scandir($this->root . '/dir'));
    }

    public function testAFileLargerThanTheFreeSpaceIsRefusedBeforeItStarts(): void
    {
        self::assertSame(409, $this->sendPart(0, 'one', size: \PHP_INT_MAX));
        self::assertStringContainsString('free space', self::jsonResponse($this->client)['detail']);
        self::assertSame(['.', '..', 'dir'], scandir($this->root));
    }

    /**
     * With two real ones: the root of the file manager is "/", the only folder that has both, and a link leads to the
     * second one, as if it was mounted there.
     */
    public function testAFileForAnotherDiskIsOnThatDiskFromItsFirstPart(): void
    {
        $disk = '/dev/shm/file-manager-upload-' . bin2hex(random_bytes(4));
        if (!@mkdir($disk)) {
            self::markTestSkipped('/dev/shm is not there.');
        }
        $folder = $this->tempDir . '/disk';
        symlink($disk, $folder);
        $temporary = $disk . self::TEMPORARY;
        $abandoned = $disk . '/.fm-uploads/' . str_repeat('a', 32);
        $_SERVER[self::ENV] = $_ENV[self::ENV] = '/';
        try {
            if (stat($disk)['dev'] === stat($this->tempDir)['dev']) {
                self::markTestSkipped('/dev/shm is on the disk of the temporary files.');
            }
            $this->fs->dumpFile($abandoned, 'old');
            touch($abandoned, time() - 86400 - 60);
            self::assertSame(200, $this->sendPart(0, 'one', values: ['original_path' => 'Saga/film.mkv'], folder: $folder));
            self::assertSame('one', file_get_contents($temporary));
            self::assertFileDoesNotExist($abandoned);
            // Another file of the same folder has arrived meanwhile
            mkdir($disk . '/Saga');
            self::assertSame(200, $this->sendPart(3, 'two', values: ['original_path' => 'Saga/film.mkv'], folder: $folder));
            self::assertSame(200, $this->sendPart(6, 'end', values: ['original_path' => 'Saga/film.mkv'], folder: $folder));
            self::assertSame('onetwoend', file_get_contents($disk . '/Saga/film.mkv'));

            self::assertSame(200, $this->sendPart(0, 'one', folder: $folder));
            self::assertSame(200, $this->send('/upload-cancel', ['upload' => self::UPLOAD, 'original_path' => 'film.mkv'], folder: $folder));
            self::assertSame(['.', '..', 'Saga'], scandir($disk));

            // The free space is the one of that disk
            self::assertSame(409, $this->sendPart(0, 'one', size: (int) disk_free_space($disk) + 1024 ** 3, folder: $folder));
            self::assertStringContainsString('free space', self::jsonResponse($this->client)['detail']);
            foreach (['/' => '/', $folder => $disk] as $id => $measured) {
                $this->client->request('GET', self::url('videos.domain_name', '/api/files/info'), ['id' => $id]);
                self::assertSame((int) disk_total_space($measured), (int) self::jsonResponse($this->client)['stats']['total'], $id);
            }
        } finally {
            $this->fs->remove([$folder, $disk]);
        }
    }

    /**
     * The root can be a folder of the system with the disks in it.
     */
    public function testTheRootDoesNotHaveToBeWritten(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root writes in every folder.');
        }
        chmod($this->root, 0555);
        try {
            self::assertSame(200, $this->sendPart(0, 'one', size: 6, values: ['original_path' => 'Saga/film.mkv']));
            self::assertSame('one', file_get_contents($this->root . '/dir' . self::TEMPORARY));
            mkdir($this->root . '/dir/Saga');
            self::assertSame(200, $this->sendPart(3, 'two', size: 6, values: ['original_path' => 'Saga/film.mkv']));
            self::assertSame('onetwo', file_get_contents($this->root . '/dir/Saga/film.mkv'));
            self::assertSame(['.', '..', 'Saga'], scandir($this->root . '/dir'));
        } finally {
            chmod($this->root, 0755);
        }
    }

    public function testAFolderThatCannotBeWrittenIsRefusedBeforeTheUploadStarts(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root writes in every folder.');
        }
        chmod($this->root . '/dir', 0555);

        foreach (['film.mkv', 'Saga/Season 1/film.mkv'] as $path) {
            self::assertSame(409, $this->sendPart(0, 'one', values: ['original_path' => $path]), $path);
            self::assertSame('The server cannot write in the folder "/dir".', self::jsonResponse($this->client)['detail']);
            self::assertSame(409, $this->send('/upload', ['original_path' => $path], 'one'), $path);
        }
        self::assertSame(['.', '..', 'dir'], scandir($this->root));
    }

    public function testAFileInThePlaceOfAFolderIsRefusedBeforeTheUploadStarts(): void
    {
        $this->fs->dumpFile($this->root . '/dir/Saga', 'a file');

        self::assertSame(409, $this->sendPart(0, 'one', values: ['original_path' => 'Saga/film.mkv']));
        self::assertSame(409, $this->send('/upload', ['original_path' => 'Saga/film.mkv'], 'one'));
        self::assertSame(['.', '..', 'dir'], scandir($this->root));
    }

    public function testRequestsThatMakeNoSenseAreRefused(): void
    {
        foreach (['', 'abc', '../../dir/film.mkv', strtoupper(self::UPLOAD), self::UPLOAD . "\n"] as $id) {
            self::assertSame(400, $this->sendPart(0, 'one', values: ['upload' => $id]), $id);
            self::assertSame(400, $this->send('/upload-cancel', ['upload' => $id, 'original_path' => 'film.mkv']), $id);
        }
        self::assertSame(400, $this->sendPart(-3, 'one'));
        self::assertSame(400, $this->sendPart(7, 'one'));
        self::assertSame(400, $this->sendPart(0, null));
        self::assertSame(400, $this->send('/upload', ['original_path' => 'film.mkv']));
        self::assertSame(['.', '..', 'dir'], scandir($this->root));
    }
}
