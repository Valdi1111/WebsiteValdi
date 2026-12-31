<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Controller\FileManagerTrait;
use App\CoreBundle\Controller\OpenedFilesTrait;
use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Repository\OpenedFileRepository;
use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Service\FileManager\FileSearcher;
use App\CoreBundle\Service\FileManager\FileTags;
use App\CoreBundle\Service\FileManager\ThumbnailMaker;
use App\Tests\CoreBundle\TestImages;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The file manager stays inside its folder: the routes of FileManagerTrait through the whole stack, on the videos
 * host.
 *
 * The actions are found by reflection and described in actions(): a new one makes the suite fail until it is added
 * there with the paths and names it reads, and is then tried with every value the others are tried with.
 */
class FileManagerConfinementTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ENV = 'VIDEOS_BASE_FOLDER';

    private const array REFUSED_PATHS = ['..', '/..', '/../outside', '/dir/../../outside', '/dir/..', '/./dir', '/dir\\file.txt', "/dir\0"];
    private const array REFUSED_NAMES = ['', ' ', '.', '..', '../new.txt', 'dir/new.txt', 'dir\\new.txt', "new\0.txt"];
    private const array REFUSED_UPLOADS = ['', '..', '../new.txt', 'dir/../../new.txt', './new.txt', 'dir/', 'dir\\new.txt'];

    private string $tempDir;
    private string $root;
    private string $outside;
    private Filesystem $fs;

    /** @var array{server: mixed, env: mixed} */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/file-manager-confinement-' . bin2hex(random_bytes(4));
        $this->root = $this->tempDir . '/root';
        $this->outside = $this->tempDir . '/outside';
        $this->previousEnv = ['server' => $_SERVER[self::ENV] ?? null, 'env' => $_ENV[self::ENV] ?? null];
        $this->useRoot($this->root);
        $this->seed();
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

    private function useRoot(string $folder): void
    {
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $folder;
    }

    private function seed(): void
    {
        $this->fs->remove([$this->root, $this->outside]);
        $this->fs->dumpFile($this->root . '/dir/file.txt', 'in dir');
        $this->fs->mkdir([$this->root . '/dir/sub', $this->root . '/target']);
        $this->fs->dumpFile($this->root . '/note.txt', 'note');
        $this->fs->rename(TestImages::image($this->root . '/dir/sub', 'png', 40, 20), $this->root . '/dir/sub/photo.png');
        $this->fs->dumpFile($this->root . '/dir/sub/saga.zip', 'opened by the worker');
        $this->fs->dumpFile($this->outside . '/secret.txt', 'secret');
    }

    private function client(string $role = 'ROLE_ADMIN_VIDEOS'): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(OpenedFileRepository::class, new InMemoryOpenedFileRepository());
        $tags = new InMemoryFileTagRepository();
        foreach (['One', 'Two'] as $name) {
            $tags->add('videos', $name, FileTagColor::Blue);
        }
        static::getContainer()->set(FileTags::class, $tags->service());
        // The routes also need ROLE_USER, which every logged-in user has
        $this->logIn($client, $this->createUser(['ROLE_USER', 'ROLE_USER_VIDEOS', $role]));

        return $client;
    }

    /**
     * Every action with a request that works, and the kind of each value it reads from the client.
     *
     * @return array<string, array{method: string, route: string, values: array<string, string|list<string>>, kinds: array<string, 'path'|'entry'|'name'|'upload'>}>
     */
    private static function actions(): array
    {
        return [
            'fmFolders' => ['method' => 'GET', 'route' => '/folders', 'values' => ['id' => '/dir'], 'kinds' => ['id' => 'path']],
            'fmFiles' => ['method' => 'GET', 'route' => '/files', 'values' => ['id' => '/dir'], 'kinds' => ['id' => 'path']],
            'fmSearch' => ['method' => 'GET', 'route' => '/search', 'values' => ['id' => '/dir', 'q' => 'file'], 'kinds' => ['id' => 'path']],
            'fmInfo' => ['method' => 'GET', 'route' => '/info', 'values' => ['id' => '/dir'], 'kinds' => ['id' => 'path']],
            'fmMeta' => ['method' => 'GET', 'route' => '/meta', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmDirect' => ['method' => 'GET', 'route' => '/direct', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmPreview' => ['method' => 'GET', 'route' => '/preview', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmThumbnail' => ['method' => 'GET', 'route' => '/thumbnail', 'values' => ['id' => '/dir/sub/photo.png'], 'kinds' => ['id' => 'path']],
            'fmTextGet' => ['method' => 'GET', 'route' => '/text', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmTextPost' => ['method' => 'POST', 'route' => '/text', 'values' => ['id' => '/note.txt', 'content' => 'new'], 'kinds' => ['id' => 'path']],
            'fmMakeFolder' => ['method' => 'POST', 'route' => '/make-folder', 'values' => ['id' => '/dir', 'name' => 'new'], 'kinds' => ['id' => 'path', 'name' => 'name']],
            'fmMakeFile' => ['method' => 'POST', 'route' => '/make-file', 'values' => ['id' => '/dir', 'name' => 'new.txt'], 'kinds' => ['id' => 'path', 'name' => 'name']],
            'fmRenameFolder' => ['method' => 'POST', 'route' => '/rename-folder', 'values' => ['id' => '/dir', 'name' => 'new'], 'kinds' => ['id' => 'entry', 'name' => 'name']],
            'fmRenameFile' => ['method' => 'POST', 'route' => '/rename-file', 'values' => ['id' => '/note.txt', 'name' => 'new.txt'], 'kinds' => ['id' => 'entry', 'name' => 'name']],
            // A move, which needs no worker (FileManagerPasteTest)
            'fmPaste' => ['method' => 'POST', 'route' => '/paste', 'values' => ['action' => 'move', 'files' => ['/note.txt'], 'to' => '/target'], 'kinds' => ['files' => 'entry', 'to' => 'path']],
            'fmExtract' => ['method' => 'POST', 'route' => '/extract', 'values' => ['id' => '/dir/sub/saga.zip'], 'kinds' => ['id' => 'entry']],
            'fmDeleteFolder' => ['method' => 'POST', 'route' => '/delete-folder', 'values' => ['id' => '/dir'], 'kinds' => ['id' => 'entry']],
            'fmDeleteFile' => ['method' => 'POST', 'route' => '/delete-file', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'entry']],
            'fmUpload' => ['method' => 'POST', 'route' => '/upload', 'values' => ['id' => '/dir', 'original_path' => 'Folder/new.txt'], 'kinds' => ['id' => 'path', 'original_path' => 'upload']],
            'fmUploadPart' => [
                'method' => 'POST',
                'route' => '/upload-part',
                'values' => ['id' => '/dir', 'original_path' => 'Folder/new.txt', 'upload' => str_repeat('a', 32), 'offset' => '0', 'size' => '8'],
                'kinds' => ['id' => 'path', 'original_path' => 'upload'],
            ],
            'fmUploadCancel' => [
                'method' => 'POST',
                'route' => '/upload-cancel',
                'values' => ['id' => '/dir', 'original_path' => 'Folder/new.txt', 'upload' => str_repeat('a', 32)],
                'kinds' => ['id' => 'path', 'original_path' => 'upload'],
            ],
            'fmPosition' => ['method' => 'GET', 'route' => '/position', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmPositions' => ['method' => 'GET', 'route' => '/positions', 'values' => ['id' => '/dir'], 'kinds' => ['id' => 'path']],
            'fmSavePosition' => ['method' => 'POST', 'route' => '/position', 'values' => ['id' => '/note.txt', 'position' => '10', 'duration' => '60'], 'kinds' => ['id' => 'path']],
            'fmRecent' => ['method' => 'GET', 'route' => '/recent', 'values' => [], 'kinds' => []],
            'fmAddRecent' => ['method' => 'POST', 'route' => '/recent', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmRemoveRecent' => ['method' => 'POST', 'route' => '/recent/remove', 'values' => ['id' => '/note.txt'], 'kinds' => ['id' => 'path']],
            'fmClearRecent' => ['method' => 'POST', 'route' => '/recent/clear', 'values' => [], 'kinds' => []],
            'fmTags' => ['method' => 'GET', 'route' => '/tags', 'values' => [], 'kinds' => []],
            'fmChangeTags' => ['method' => 'POST', 'route' => '/tags/change', 'values' => ['files' => ['/note.txt'], 'add' => ['New']], 'kinds' => ['files' => 'entry']],
            'fmEditTag' => ['method' => 'POST', 'route' => '/tags/edit', 'values' => ['tag' => '1', 'name' => 'Renamed', 'color' => 'red'], 'kinds' => []],
            'fmDeleteTag' => ['method' => 'POST', 'route' => '/tags/delete', 'values' => ['tag' => '2'], 'kinds' => []],
            // The icons of the bundle: it reads nothing of the folder
            'fmIcons' => ['method' => 'GET', 'route' => '/icons/small/file/none.svg', 'values' => [], 'kinds' => []],
        ];
    }

    /**
     * @param array<string, string|list<string>> $values
     */
    private function send(KernelBrowser $client, string $action, array $values): int
    {
        ['method' => $method, 'route' => $route] = self::actions()[$action];
        $url = self::url('videos.domain_name', '/api/files' . $route);
        if ($action === 'fmUpload' || $action === 'fmUploadPart') {
            $source = $this->tempDir . '/upload.txt';
            $this->fs->dumpFile($source, 'uploaded');
            $client->request('POST', $url . '?' . http_build_query(['id' => $values['id']]), array_diff_key($values, ['id' => null]), ['file' => new UploadedFile($source, 'upload.txt', 'text/plain', null, true)]);
        } elseif ($action === 'fmUploadCancel') {
            $client->jsonRequest('POST', $url . '?' . http_build_query(['id' => $values['id']]), array_diff_key($values, ['id' => null]));
        } elseif ($method === 'POST') {
            $client->jsonRequest('POST', $url, $values);
        } else {
            $client->request($method, $url, $values);
        }

        return $client->getResponse()->getStatusCode();
    }

    /**
     * Every entry of the two folders, with the bytes of the files and the targets of the links.
     *
     * @return array<string, string|null>
     */
    private function snapshot(): array
    {
        clearstatcache();
        $entries = [];
        foreach ([$this->root, $this->outside] as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $item) {
                /** @var \SplFileInfo $item */
                $entries[substr($item->getPathname(), strlen($this->tempDir) + 1)] = match (true) {
                    $item->isLink() => '-> ' . readlink($item->getPathname()),
                    $item->isDir() => null,
                    default => (string) file_get_contents($item->getPathname()),
                };
            }
        }
        ksort($entries);

        return $entries;
    }

    /**
     * Sends every action once per value of $candidates of the kind of each parameter, and expects $status with the
     * disk as it was.
     *
     * @param array<'path'|'entry'|'name'|'upload', list<string>> $candidates
     */
    private function assertEveryActionAnswers(int $status, array $candidates): void
    {
        $client = $this->client();
        $before = $this->snapshot();
        $tried = 0;
        foreach (self::actions() as $action => ['values' => $values, 'kinds' => $kinds]) {
            foreach ($kinds as $parameter => $kind) {
                foreach ($candidates[$kind] ?? [] as $candidate) {
                    $description = sprintf('%s with %s = %s', $action, $parameter, json_encode($candidate));
                    $value = is_array($values[$parameter]) ? [...$values[$parameter], $candidate] : $candidate;
                    self::assertSame($status, $this->send($client, $action, [...$values, $parameter => $value]), $description);
                    self::assertNotSame('', self::jsonResponse($client)['detail'], $description);
                    self::assertSame($before, $this->snapshot(), $description . ' changed the disk');
                    ++$tried;
                }
            }
        }
        self::assertGreaterThan(0, $tried);
    }

    /**
     * @return list<string>
     */
    private static function titles(KernelBrowser $client): array
    {
        return array_column(self::jsonResponse($client), 'title');
    }

    public function testEveryActionIsDescribedAndWorks(): void
    {
        $actions = [];
        foreach ((new \ReflectionClass(FileManagerTrait::class))->getMethods() as $method) {
            if ($method->getAttributes(Route::class) !== []) {
                $actions[] = $method->getName();
            }
        }
        self::assertEqualsCanonicalizing($actions, array_keys(self::actions()), 'Describe the new action in actions(), with every path and name it reads.');

        $client = $this->client();
        foreach (self::actions() as $action => ['values' => $values]) {
            if ($action === 'fmIcons') {
                continue; // relative to public/, which is not the current folder of the tests
            }
            $this->seed();
            self::assertSame(200, $this->send($client, $action, $values), $action);
        }
    }

    public function testPathsThatAreNotPlainAreRefusedByEveryAction(): void
    {
        $this->assertEveryActionAnswers(400, [
            'path' => self::REFUSED_PATHS,
            'entry' => self::REFUSED_PATHS,
            'name' => self::REFUSED_NAMES,
            'upload' => self::REFUSED_UPLOADS,
        ]);
    }

    public function testTheRootCannotBeRenamedMovedCopiedOrDeleted(): void
    {
        $this->assertEveryActionAnswers(400, ['entry' => ['/', '', '//', '.']]);
    }

    public function testLinksThatLeadOutsideAndBrokenLinksDoNotExistForAnyAction(): void
    {
        symlink($this->outside, $this->root . '/outside-dir');
        symlink($this->outside . '/secret.txt', $this->root . '/outside.txt');
        symlink($this->outside . '/created.txt', $this->root . '/broken');
        foreach (['outside.txt' => '/secret.txt', 'broken' => '/created.txt'] as $name => $target) {
            symlink($this->outside . $target, $this->root . '/dir/' . $name);
        }
        symlink($this->outside, $this->root . '/dir/outside-dir');

        $paths = ['/outside-dir', '/outside-dir/secret.txt', '/outside-dir/created.txt', '/outside.txt', '/broken'];
        $this->assertEveryActionAnswers(404, [
            'path' => $paths,
            'entry' => $paths,
            'upload' => ['outside-dir/created.txt', 'outside.txt', 'broken'],
        ]);
        // The rename works in the root and the creations in /dir: the same names are in both
        $this->assertNamesAreRefused(['outside-dir', 'outside.txt', 'broken']);
    }

    /**
     * @param list<string> $names
     */
    private function assertNamesAreRefused(array $names): void
    {
        self::ensureKernelShutdown();
        $this->assertEveryActionAnswers(404, ['name' => $names]);
    }

    public function testListingsLeaveOutTheLinksThatLeadOutsideAndTheBrokenOnes(): void
    {
        symlink($this->root . '/dir', $this->root . '/inside-dir');
        symlink('note.txt', $this->root . '/inside.txt');
        symlink($this->outside, $this->root . '/outside-dir');
        symlink($this->outside . '/secret.txt', $this->root . '/outside.txt');
        symlink($this->root . '/nothing', $this->root . '/broken');
        symlink($this->outside, $this->root . '/target/outside-dir');

        $client = $this->client();
        self::assertSame(200, $this->send($client, 'fmFiles', ['id' => '/']));
        self::assertSame(['dir', 'inside-dir', 'target', 'inside.txt', 'note.txt'], self::titles($client));
        self::assertSame(200, $this->send($client, 'fmFiles', ['id' => '/', 'search' => 't']));
        self::assertSame(['inside.txt', 'note.txt'], self::titles($client));

        self::assertSame(200, $this->send($client, 'fmFolders', ['id' => '/']));
        self::assertSame(['dir', 'inside-dir', 'target'], self::titles($client));
        self::assertSame(['/dir/sub/', '/inside-dir/sub/'], [
            self::jsonResponse($client)[0]['children'][0]['id'],
            self::jsonResponse($client)[1]['children'][0]['id'],
        ]);
        // "target" only holds a link that is not shown: nothing to expand, at any depth
        self::assertTrue(self::jsonResponse($client)[2]['isLeaf']);
        self::assertSame(200, $this->send($client, 'fmFolders', ['id' => '/', 'depth' => '0']));
        self::assertSame([false, false, true], array_column(self::jsonResponse($client), 'isLeaf'));

        // A link that stays inside works like the folder it points to
        self::assertSame(200, $this->send($client, 'fmTextGet', ['id' => '/inside-dir/file.txt']));
        self::assertSame('in dir', $client->getResponse()->getContent());
    }

    public function testTheFolderTreeEndsWithLinksThatLeadBack(): void
    {
        symlink($this->root, $this->root . '/dir/sub/up');
        symlink($this->root . '/target', $this->root . '/dir/to-target');
        symlink($this->root . '/dir', $this->root . '/target/to-dir');

        $client = $this->client();
        self::assertSame(200, $this->send($client, 'fmFolders', ['id' => '/']));

        $ids = [];
        $collect = static function (array $folders) use (&$collect, &$ids): void {
            foreach ($folders as $folder) {
                $ids[] = $folder['id'];
                $collect($folder['children']);
            }
        };
        $collect(self::jsonResponse($client));
        self::assertSame([
            '/dir/', '/dir/sub/', '/dir/sub/up/', '/dir/to-target/', '/dir/to-target/to-dir/',
            '/target/', '/target/to-dir/', '/target/to-dir/sub/', '/target/to-dir/sub/up/', '/target/to-dir/to-target/',
        ], $ids);
    }

    public function testDeletingAFolderNeverDeletesWhatItsLinksPointTo(): void
    {
        $this->fs->mkdir($this->root . '/holder/deep');
        symlink($this->root . '/dir', $this->root . '/holder/inside');
        symlink($this->outside, $this->root . '/holder/deep/outside');
        symlink($this->outside . '/secret.txt', $this->root . '/holder/secret.txt');
        symlink($this->root . '/nothing', $this->root . '/holder/broken');

        $client = $this->client();
        self::assertSame(200, $this->send($client, 'fmDeleteFolder', ['id' => '/holder/']));

        self::assertDirectoryDoesNotExist($this->root . '/holder');
        self::assertSame('in dir', file_get_contents($this->root . '/dir/file.txt'));
        self::assertSame('secret', file_get_contents($this->outside . '/secret.txt'));
    }

    public function testDeletingALinkedFolderDeletesTheLink(): void
    {
        symlink($this->root . '/dir', $this->root . '/link');

        $client = $this->client();
        self::assertSame(200, $this->send($client, 'fmDeleteFolder', ['id' => '/link/']));

        self::assertFalse(is_link($this->root . '/link'));
        self::assertSame('in dir', file_get_contents($this->root . '/dir/file.txt'));
        self::assertDirectoryExists($this->root . '/dir/sub');
    }

    public function testANameInUseIsRefusedWhateverUsesIt(): void
    {
        symlink($this->root . '/target', $this->root . '/folder-link');
        symlink($this->root . '/note.txt', $this->root . '/file-link');
        $before = $this->snapshot();

        $client = $this->client();
        foreach (['folder-link', 'file-link', 'target', 'note.txt'] as $name) {
            $requests = [
                'fmMakeFile' => ['id' => '/', 'name' => $name],
                'fmMakeFolder' => ['id' => '/', 'name' => $name],
                'fmRenameFolder' => ['id' => '/dir', 'name' => $name],
                'fmUpload' => ['id' => '/', 'original_path' => $name],
                'fmUploadPart' => ['id' => '/', 'original_path' => $name, 'upload' => str_repeat('a', 32), 'offset' => '0', 'size' => '8'],
            ];
            if ($name !== 'note.txt') {
                $requests['fmRenameFile'] = ['id' => '/note.txt', 'name' => $name];
            }
            foreach ($requests as $action => $values) {
                self::assertSame(409, $this->send($client, $action, $values), $action . ' ' . $name);
                self::assertMatchesRegularExpression('/already (exists|in use)/', self::jsonResponse($client)['detail'], $action . ' ' . $name);
                self::assertSame($before, $this->snapshot(), $action . ' ' . $name . ' changed the disk');
            }
        }
    }

    public function testEveryFormOfAPathGivesTheSameIds(): void
    {
        $client = $this->client();
        foreach (['/dir', 'dir', '/dir/', 'dir/'] as $path) {
            self::assertSame(200, $this->send($client, 'fmFiles', ['id' => $path]), $path);
            self::assertSame(['/dir/sub/', '/dir/file.txt'], array_column(self::jsonResponse($client), 'id'), $path);
        }
        foreach (['/', ''] as $path) {
            self::assertSame(200, $this->send($client, 'fmMakeFile', ['id' => $path, 'name' => 'I see.. Dragon' . strlen($path) . '.epub']));
            self::assertSame('/I see.. Dragon' . strlen($path) . '.epub', self::jsonResponse($client)['id']);
        }
        self::assertSame(200, $this->send($client, 'fmUpload', ['id' => '/', 'original_path' => 'Saga/Volume 1/a.txt']));
        self::assertSame('uploaded', file_get_contents($this->root . '/Saga/Volume 1/a.txt'));
    }

    public function testAMissingFolderAndAnUnsupportedNameAreCleanErrors(): void
    {
        $client = $this->client();
        self::assertSame(404, $this->send($client, 'fmFolders', ['id' => '/nothing']));
        self::assertSame(404, $this->send($client, 'fmFiles', ['id' => '/nothing']));
        self::assertSame(404, $this->send($client, 'fmFiles', ['id' => '/d*']));
        self::assertSame(409, $this->send($client, 'fmDirect', ['id' => '/nothing.txt']));
        // Control characters, which Flysystem does not take
        self::assertSame(400, $this->send($client, 'fmMakeFile', ['id' => '/', 'name' => "a\tb.txt"]));
        self::assertSame(400, $this->send($client, 'fmMakeFolder', ['id' => '/', 'name' => "a\nb"]));
        self::assertSame(400, $this->send($client, 'fmRenameFile', ['id' => '/note.txt', 'name' => "a\tb.txt"]));
    }

    public function testAnUploadThatDidNotArriveIsACleanError(): void
    {
        $client = $this->client();
        $before = $this->snapshot();
        $url = self::url('videos.domain_name', '/api/files/upload?id=/dir');
        $max = UploadedFile::getMaxFilesize();

        // Over upload_max_filesize: PHP keeps the other fields, and marks the file
        $client->request('POST', $url, ['original_path' => 'new.txt'], ['file' => new UploadedFile($this->root . '/none', 'new.txt', null, UPLOAD_ERR_INI_SIZE, true)]);
        self::assertSame(413, $client->getResponse()->getStatusCode());
        self::assertSame(sprintf('The file is too large: %d MB at most.', $max / 1024 ** 2), self::jsonResponse($client)['detail']);

        // Over post_max_size: PHP drops the whole body
        $client->request('POST', $url, server: ['CONTENT_LENGTH' => (string) ($max + 1)]);
        self::assertSame(413, $client->getResponse()->getStatusCode());

        $client->request('POST', $url, ['original_path' => 'new.txt'], ['file' => new UploadedFile($this->root . '/none', 'new.txt', null, UPLOAD_ERR_PARTIAL, true)]);
        self::assertSame(400, $client->getResponse()->getStatusCode());
        self::assertSame('The file did not arrive whole: try again.', self::jsonResponse($client)['detail']);

        self::assertSame($before, $this->snapshot());
    }

    public function testSearchIsPlainTextWhateverItsCase(): void
    {
        foreach (['Città (2024).txt', 'a+b [x].txt', 'price$0.txt', 'one/deep.txt'] as $file) {
            $this->fs->dumpFile($this->root . '/search/' . $file, '');
        }

        $client = $this->client();
        $expected = [
            '' => ['one', 'a+b [x].txt', 'Città (2024).txt', 'price$0.txt'],
            'CITTÀ (' => ['Città (2024).txt'],
            '(' => ['Città (2024).txt'],
            '[X]' => ['a+b [x].txt'],
            'a+b' => ['a+b [x].txt'],
            '$0' => ['price$0.txt'],
            '0' => ['Città (2024).txt', 'price$0.txt'],
            '.*' => [],
            'a|b' => [],
            '/' => [],
            '\\' => [],
            'one' => [],
        ];
        foreach ($expected as $search => $titles) {
            self::assertSame(200, $this->send($client, 'fmFiles', ['id' => '/search', 'search' => (string) $search]), (string) $search);
            self::assertSame($titles, self::titles($client), (string) $search);
        }
    }

    public function testTheSearchAnswersWithTheEntriesOfTheListings(): void
    {
        $this->fs->dumpFile($this->root . '/dir/sub/Notes (2024).txt', 'abc');
        $this->fs->mkdir($this->root . '/dir/notes');
        symlink($this->outside . '/secret.txt', $this->root . '/dir/note outside.txt');
        // A path that cannot be written in JSON must not cost the other results
        $this->fs->dumpFile($this->root . "/dir/caf\xe9/note.txt", '');
        $client = $this->client('ROLE_USER_VIDEOS');

        self::assertSame(200, $this->send($client, 'fmSearch', ['id' => '/', 'q' => 'NOTE']));
        $answer = self::jsonResponse($client);
        self::assertSame(['/note.txt', '/dir/notes/', '/dir/sub/Notes (2024).txt'], array_column($answer['entries'], 'id'));
        self::assertSame([3, false, false], [$answer['total'], $answer['truncated'], $answer['incomplete']]);
        // The same entry, however it was found
        self::assertSame(200, $this->send($client, 'fmFiles', ['id' => '/dir/sub']));
        self::assertSame(self::jsonResponse($client)[0], $answer['entries'][2]);

        self::assertSame(200, $this->send($client, 'fmSearch', ['id' => '/dir/', 'q' => 'note']));
        self::assertSame(['/dir/notes/', '/dir/sub/Notes (2024).txt'], array_column(self::jsonResponse($client)['entries'], 'id'));

        self::assertSame(400, $this->send($client, 'fmSearch', ['id' => '/', 'q' => 'n']));
        self::assertSame('Type at least 2 characters to search.', self::jsonResponse($client)['detail']);
        self::assertSame(400, $this->send($client, 'fmSearch', ['id' => '/']));
        self::assertSame(404, $this->send($client, 'fmSearch', ['id' => '/nothing', 'q' => 'note']));
        self::assertSame(404, $this->send($client, 'fmSearch', ['id' => '/note.txt', 'q' => 'note']));
    }

    /**
     * The sessions are locked in the database: with the session open, every other request of the user would wait for the
     * end of the search.
     */
    public function testTheSearchDoesNotKeepTheSessionOpen(): void
    {
        $client = $this->client();
        $requests = static::getContainer()->get('request_stack');
        // The searcher looks at the clock while it works
        $clock = new class($requests) implements ClockInterface {
            /** @var list<bool> */
            public array $sessionOpen = [];

            public function __construct(private readonly \Symfony\Component\HttpFoundation\RequestStack $requests)
            {
            }

            public function now(): \DateTimeImmutable
            {
                $this->sessionOpen[] = $this->requests->getSession()->isStarted();

                return new \DateTimeImmutable('@0');
            }
        };
        static::getContainer()->set(FileSearcher::class, new FileSearcher($clock));

        self::assertSame(200, $this->send($client, 'fmSearch', ['id' => '/', 'q' => 'note']));
        self::assertNotSame([], $clock->sessionOpen);
        self::assertNotContains(true, $clock->sessionOpen);
        // Still logged in afterwards
        self::assertSame(200, $this->send($client, 'fmSearch', ['id' => '/', 'q' => 'note']));
    }

    public function testAThumbnailAndItsAbsenceStayInTheBrowser(): void
    {
        $client = $this->client('ROLE_USER_VIDEOS');
        self::assertSame(200, $this->send($client, 'fmThumbnail', ['id' => '/dir/sub/photo.png']));
        self::assertSame([40, 20, 'image/webp'], TestImages::describe((string) $client->getResponse()->getContent()));
        self::assertSame('max-age=' . ThumbnailMaker::KEEP_SECONDS . ', private', $client->getResponse()->headers->get('Cache-Control'));

        // A file that is not an image or a video: the page keeps its icon and does not ask again
        self::assertSame(404, $this->send($client, 'fmThumbnail', ['id' => '/note.txt']));
        self::assertSame('', $client->getResponse()->getContent());
        self::assertSame('max-age=' . ThumbnailMaker::KEEP_FAILURE_SECONDS . ', private', $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAThumbnailIsAskedForAgainWhileTheServerIsBusy(): void
    {
        $client = $this->client();
        $thumbnails = $this->createStub(ThumbnailMaker::class);
        $thumbnails->method('get')->willThrowException(FileManagerException::busy('Too many thumbnails are being made: try again later.', 1));
        static::getContainer()->set(ThumbnailMaker::class, $thumbnails);

        self::assertSame(503, $this->send($client, 'fmThumbnail', ['id' => '/dir/sub/photo.png']));
        // The page tells it from the 503 of a missing root, which has no such header
        self::assertResponseHeaderSame('Retry-After', '1');
        self::assertStringNotContainsString('max-age=' . ThumbnailMaker::KEEP_FAILURE_SECONDS, (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAThumbnailDoesNotKeepTheSessionOpen(): void
    {
        $client = $this->client();
        $requests = static::getContainer()->get('request_stack');
        $sessionOpen = null;
        $thumbnails = $this->createStub(ThumbnailMaker::class);
        $thumbnails->method('get')->willReturnCallback(static function () use ($requests, &$sessionOpen): string {
            $sessionOpen = $requests->getSession()->isStarted();

            return 'webp bytes';
        });
        static::getContainer()->set(ThumbnailMaker::class, $thumbnails);

        self::assertSame(200, $this->send($client, 'fmThumbnail', ['id' => '/dir/sub/photo.png']));
        self::assertFalse($sessionOpen);
    }

    public function testTheRootMayBeALink(): void
    {
        symlink($this->root, $this->tempDir . '/link');
        $this->useRoot($this->tempDir . '/link');

        $client = $this->client();
        self::assertSame(200, $this->send($client, 'fmFiles', ['id' => '/']));
        self::assertSame(['dir', 'target', 'note.txt'], self::titles($client));
        self::assertSame(200, $this->send($client, 'fmMakeFolder', ['id' => '/dir/', 'name' => 'new']));
        self::assertDirectoryExists($this->root . '/dir/new');
    }

    /**
     * OpenedFilesTrait writes no file: only the rows of the user who asks.
     */
    public function testRegularUsersReadAndDoNotWrite(): void
    {
        $client = $this->client('ROLE_USER_VIDEOS');
        $before = $this->snapshot();
        foreach (self::actions() as $action => ['method' => $method, 'values' => $values]) {
            if ($action !== 'fmIcons') {
                self::assertSame($method === 'GET' || method_exists(OpenedFilesTrait::class, $action) ? 200 : 403, $this->send($client, $action, $values), $action);
            }
        }
        self::assertSame($before, $this->snapshot());
    }
}
