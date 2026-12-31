<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Repository\OpenedFileRepository;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\FileManager\FileMover;
use App\CoreBundle\Service\FileManager\FileTags;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;

/**
 * "Paste" and "Extract" on the videos host, from the request to the end of the work of the worker. The paths and the roles
 * of the requests are tried by FileManagerConfinementTest, a file that is copied by FileMoverTest, an archive by
 * ArchiveExtractorTest.
 */
class FileManagerPasteTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ENV = 'VIDEOS_BASE_FOLDER';

    private string $root;
    private Filesystem $fs;
    private KernelBrowser $client;
    private InMemoryOpenedFileRepository $openedFiles;
    private InMemoryFileTagRepository $tags;

    /** @var array{server: mixed, env: mixed} */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir() . '/file-manager-paste-' . bin2hex(random_bytes(4));
        foreach (['/a.mkv' => 'one', '/b.mkv' => 'two', '/Trips/c.mkv' => 'three', '/Films (2026)/b.mkv' => 'of someone else'] as $path => $content) {
            $this->fs->dumpFile($this->root . $path, $content);
        }
        $this->previousEnv = ['server' => $_SERVER[self::ENV] ?? null, 'env' => $_ENV[self::ENV] ?? null];
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $this->root;

        $this->client = $this->createClientWithoutDatabase();
        $container = static::getContainer();
        $container->set(OpenedFileRepository::class, $this->openedFiles = new InMemoryOpenedFileRepository());
        $this->tags = new InMemoryFileTagRepository();
        $container->set(FileTags::class, $this->tags->service());
        $container->get('core.activity.cache')->clear();
        $container->set(ActivityPublisher::class, new ActivityPublisher($container->get(ActivityLog::class), $this->createStub(HubInterface::class), new Clock(), new NullLogger()));
        $this->logIn($this->client, $this->createUser(['ROLE_USER', 'ROLE_USER_VIDEOS', 'ROLE_ADMIN_VIDEOS']));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->fs->remove($this->root);
        foreach (['server' => '_SERVER', 'env' => '_ENV'] as $key => $global) {
            if ($this->previousEnv[$key] === null) {
                unset($GLOBALS[$global][self::ENV]);
            } else {
                $GLOBALS[$global][self::ENV] = $this->previousEnv[$key];
            }
        }
    }

    public function testAMoveOnTheSameDiskIsOverWithTheRequest(): void
    {
        $answer = $this->paste('move', ['/a.mkv', '/Trips/c.mkv'], '/Films (2026)');

        self::assertSame([['/a.mkv', '/Films (2026)/a.mkv'], ['/Trips/c.mkv', '/Films (2026)/c.mkv']], array_map(static fn (array $moved): array => [$moved['id'], $moved['file']['id']], $answer['moved']));
        self::assertSame([[], false], [$answer['refused'], $answer['queued']]);
        self::assertSame(['a.mkv', 'b.mkv', 'c.mkv'], $this->names('/Films (2026)'));
        self::assertSame([['Films (2026)', 'Trips', 'b.mkv'], []], [$this->names('/'), $this->names('/Trips')]);
        self::assertSame(3, $answer['moved'][0]['file']['size'], 'The entry of the listings');
        self::assertQueuedMessageCount(0, 'files_async');
        self::assertSame([], $this->activities());
    }

    public function testTheWorkerDoesTheCopies(): void
    {
        $this->openedFiles->savePosition(self::user(), 'videos', '/a.mkv', 10, 100);

        self::assertSame(['moved' => [], 'refused' => [], 'queued' => true], $this->paste('copy', ['/a.mkv', '/b.mkv', 'a.mkv/'], '/Films (2026)/'));

        self::assertSame(['b.mkv'], $this->names('/Films (2026)'));
        [$row] = $this->activities();
        self::assertSame(
            ['Copy 2 files', 'queued', 0, 6, true, true, null],
            [$row['title'], $row['status'], $row['processed'], $row['total'], $row['in_bytes'], $row['can_stop'], $row['library']],
        );
        self::assertSame('videos.files.' . $row['id'], $row['key']);
        self::assertSame(['/files/Films%20%282026%29', ['/files/Films%20%282026%29']], [$row['link'], $row['pages']]);

        self::assertSame(1, self::consumeQueuedMessages('files_async'));

        self::assertSame(['a.mkv', 'b (1).mkv', 'b.mkv'], $this->names('/Films (2026)'));
        self::assertSame(['one', 'two'], [file_get_contents($this->root . '/Films (2026)/a.mkv'), file_get_contents($this->root . '/Films (2026)/b (1).mkv')]);
        self::assertSame(['Films (2026)', 'Trips', 'a.mkv', 'b.mkv'], $this->names('/'));
        self::assertSame(['completed', 6, null], [$this->activities()[0]['status'], $this->activities()[0]['processed'], $this->activities()[0]['result']]);
        self::assertSame(['/a.mkv'], array_column($this->openedFiles->rows, 'path'), 'A copy was not played');
    }

    /**
     * Only the answer to "is it on the same disk?" is simulated: the worker then copies the file and deletes the original
     * for real, on one disk. FileMoverTest has a move between two real ones.
     */
    public function testAMoveToAnotherDiskIsForTheWorker(): void
    {
        $container = static::getContainer();
        $container->set(FileMover::class, new class(new LockFactory(new InMemoryStore()), $this->openedFiles, $this->tags->service(), new NullLogger()) extends FileMover {
            public function isOnTheDiskOf(\App\CoreBundle\Model\FileManager\FileManagerRoot $root, string $path, string $folder): bool
            {
                return $path === '/a.mkv';
            }
        });
        touch($this->root . '/Trips/c.mkv', 1_700_000_000);
        $this->openedFiles->savePosition(self::user(), 'videos', '/Trips/c.mkv', 10, 100);

        $answer = $this->paste('move', ['/a.mkv', '/b.mkv', '/Trips/c.mkv'], '/Films (2026)');

        self::assertSame(['/a.mkv'], array_column($answer['moved'], 'id'));
        self::assertSame([['id' => '/b.mkv', 'reason' => 'A file with this name already exists in destination!']], $answer['refused']);
        self::assertTrue($answer['queued']);
        self::assertFileExists($this->root . '/Trips/c.mkv');
        [$row] = $this->activities();
        self::assertSame(['Move 1 file', ['/files/Films%20%282026%29', '/files/Trips']], [$row['title'], $row['pages']]);

        self::consumeQueuedMessages('files_async');

        self::assertSame(['a.mkv', 'b.mkv', 'c.mkv'], $this->names('/Films (2026)'));
        self::assertSame([], $this->names('/Trips'));
        self::assertSame(1_700_000_000, filemtime($this->root . '/Films (2026)/c.mkv'));
        self::assertSame(['/Films (2026)/c.mkv'], array_column($this->openedFiles->rows, 'path'));
        self::assertSame('completed', $this->activities()[0]['status']);
    }

    public function testWhatIsRefusedDoesNotStopTheOthers(): void
    {
        $answer = $this->paste('move', ['/b.mkv', '/gone.mkv', '/Trips', '/a.mkv'], '/Films (2026)');

        self::assertSame(['/a.mkv'], array_column($answer['moved'], 'id'));
        self::assertSame([
            ['id' => '/gone.mkv', 'reason' => 'File not found!'],
            ['id' => '/Trips', 'reason' => 'File not found!'],
            ['id' => '/b.mkv', 'reason' => 'A file with this name already exists in destination!'],
        ], $answer['refused']);
        self::assertSame('of someone else', file_get_contents($this->root . '/Films (2026)/b.mkv'));
        self::assertSame('two', file_get_contents($this->root . '/b.mkv'));

        self::assertSame(['moved' => [], 'refused' => [['id' => '/gone.mkv', 'reason' => 'File not found!']], 'queued' => false], $this->paste('copy', ['/gone.mkv'], '/Trips'));
        self::assertQueuedMessageCount(0, 'files_async');
    }

    public function testTheWholePasteIsRefusedWithoutRoomForIt(): void
    {
        $file = fopen($this->root . '/huge.mkv', 'wb');
        // A hole: it takes no room
        if (!@ftruncate($file, (int) disk_free_space($this->root) + 1024 ** 3)) {
            self::markTestSkipped('This disk takes no file larger than itself.');
        }

        self::assertSame('There is not enough free space on the disk.', $this->paste('copy', ['/a.mkv', '/huge.mkv'], '/Trips', 409)['detail']);
        self::assertQueuedMessageCount(0, 'files_async');
        self::assertSame([], $this->activities());
        // It needs none to change place
        self::assertSame(['/huge.mkv'], array_column($this->paste('move', ['/huge.mkv'], '/Trips')['moved'], 'id'));
    }

    /**
     * A rename takes the file out of its folder too.
     */
    public function testAMoveOnTheSameDiskSaysWhichFolderCannotBeWritten(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root writes in every folder.');
        }
        chmod($this->root . '/Trips', 0555);
        $reason = 'The server cannot write in the folder "/Trips".';
        try {
            self::assertSame([['id' => '/a.mkv', 'reason' => $reason]], $this->paste('move', ['/a.mkv'], '/Trips')['refused']);
            $answer = $this->paste('move', ['/Trips/c.mkv', '/a.mkv'], '/Films (2026)');
            self::assertSame([['id' => '/Trips/c.mkv', 'reason' => $reason]], $answer['refused']);
            self::assertSame(['/a.mkv'], array_column($answer['moved'], 'id'));
        } finally {
            chmod($this->root . '/Trips', 0755);
        }
        self::assertSame(['c.mkv'], $this->names('/Trips'));
    }

    public function testAFolderThatCannotBeWrittenIsRefusedBeforeTheWorkerTries(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root writes in every folder.');
        }
        chmod($this->root . '/Trips', 0555);

        self::assertSame('The server cannot write in the folder "/Trips".', $this->paste('copy', ['/a.mkv'], '/Trips', 409)['detail']);
        chmod($this->root . '/Trips', 0755);
    }

    public function testRequestsThatMakeNoSenseAreRefused(): void
    {
        foreach ([['link', ['/a.mkv']], ['', ['/a.mkv']], ['copy', []], ['copy', [['/a.mkv']]], ['copy', '/a.mkv'], ['move', [null]]] as [$action, $files]) {
            $this->paste($action, $files, '/Trips', 400);
        }
        self::assertSame('Destination folder not found!', $this->paste('copy', ['/a.mkv'], '/gone', 409)['detail']);
        self::assertSame('Destination folder not found!', $this->paste('move', ['/a.mkv'], '/b.mkv', 409)['detail']);
        self::assertSame(['Films (2026)', 'Trips', 'a.mkv', 'b.mkv'], $this->names('/'));
    }

    public function testAPasteStoppedWhileItWaits(): void
    {
        $this->paste('copy', ['/a.mkv'], '/Trips');
        $this->paste('copy', ['/b.mkv'], '/Trips');
        $rows = $this->activities();

        $this->client->jsonRequest('POST', self::url('videos.domain_name', "/api/activity/videos/{$rows[0]['id']}/stop"));
        self::assertResponseIsSuccessful();
        self::assertSame(['queued', 'stopped'], array_column($this->activities(), 'status'));

        self::consumeQueuedMessages('files_async');
        self::assertSame(['b.mkv', 'c.mkv'], $this->names('/Trips'));
        self::assertEqualsCanonicalizing(['completed', 'stopped'], array_column($this->activities(), 'status'));
    }

    public function testTheWorkerExtractsAnArchive(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->root . '/Films (2026)/Saga.ZIP', \ZipArchive::CREATE);
        $zip->addFromString('one.mkv', 'one');
        $zip->addFromString('two.mkv', 'two');
        $zip->close();
        $this->fs->mkdir($this->root . '/Films (2026)/Saga');

        $this->extract('/Films (2026)/Saga.ZIP');

        [$row] = $this->activities();
        self::assertSame(
            ['Extract Saga.ZIP', 'queued', 0, 0, true, true, '/files/Films%20%282026%29', ['/files/Films%20%282026%29']],
            [$row['title'], $row['status'], $row['processed'], $row['total'], $row['in_bytes'], $row['can_stop'], $row['link'], $row['pages']],
        );
        self::assertSame('videos.files.' . $row['id'], $row['key']);

        self::assertSame(1, self::consumeQueuedMessages('files_async'));

        self::assertSame(['Saga', 'Saga (1)', 'Saga.ZIP', 'b.mkv'], $this->names('/Films (2026)'));
        self::assertSame(['one.mkv', 'two.mkv'], $this->names('/Films (2026)/Saga (1)'));
        [$row] = $this->activities();
        self::assertSame(
            ['completed', 6, 6, '/files/Films%20%282026%29/Saga%20%281%29', ['/files/Films%20%282026%29']],
            [$row['status'], $row['processed'], $row['total'], $row['link'], $row['pages']],
        );
    }

    public function testOnlyAZipFileIsExtracted(): void
    {
        $this->fs->dumpFile($this->root . '/comic.cbz', 'comic');
        $this->fs->mkdir($this->root . '/folder.zip');

        self::assertSame('Only a .zip file can be extracted.', $this->extract('/comic.cbz', 400)['detail']);
        self::assertSame('File not found!', $this->extract('/folder.zip', 409)['detail']);
        self::assertSame('File not found!', $this->extract('/gone.zip', 409)['detail']);
        self::assertQueuedMessageCount(0, 'files_async');
        self::assertSame([], $this->activities());
    }

    public function testTheLinkOfAFolderThatCaddyWouldNotOpen(): void
    {
        $this->fs->mkdir($this->root . '/old.PHP/x y');
        $this->paste('copy', ['/a.mkv'], '/old.PHP/x y');
        self::assertSame('/files?path=/old.PHP/x%20y', $this->activities()[0]['link']);

        $this->paste('copy', ['/Trips/c.mkv'], '/');
        self::assertSame('/files', $this->activities()[1]['link']);
    }

    /**
     * @param mixed $files
     *
     * @return array<string, mixed>
     */
    private function paste(string $action, mixed $files, string $to, int $status = 200): array
    {
        $this->client->jsonRequest('POST', self::url('videos.domain_name', '/api/files/paste'), ['action' => $action, 'files' => $files, 'to' => $to]);
        self::assertResponseStatusCodeSame($status);

        return self::jsonResponse($this->client);
    }

    /**
     * @return array<string, mixed>
     */
    private function extract(string $archive, int $status = 200): array
    {
        $this->client->jsonRequest('POST', self::url('videos.domain_name', '/api/files/extract'), ['id' => $archive]);
        self::assertResponseStatusCodeSame($status);

        return self::jsonResponse($this->client);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activities(): array
    {
        return static::getContainer()->get(ActivityLog::class)->find(ActivitySite::Videos);
    }

    /**
     * @return list<string>
     */
    private function names(string $folder): array
    {
        return array_values(array_diff(scandir($this->root . $folder), ['.', '..']));
    }

    private static function user(): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);

        return $user;
    }
}
