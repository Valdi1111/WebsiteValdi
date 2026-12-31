<?php

namespace App\Tests\BooksBundle\Controller;

use App\AnimeBundle\Controller\ApiFilesController as AnimeApiFilesController;
use App\AnimeBundle\Controller\ApiFilmFilesController as AnimeApiFilmFilesController;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\BooksBundle\Controller\ApiFilesController as BooksApiFilesController;
use App\BooksBundle\Entity\Library;
use App\CoreBundle\Controller\FileTagsTrait;
use App\CoreBundle\Controller\OpenedFilesTrait;
use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Model\FileManager\FileTagColor;
use App\CoreBundle\Service\FileManager\ExtractProgress;
use App\CoreBundle\Service\FileManager\FileMetadataReader;
use App\CoreBundle\Service\FileManager\FileMover;
use App\CoreBundle\Service\FileManager\FileTags;
use App\CoreBundle\Service\FileManager\PasteProgress;
use App\CoreBundle\Service\FileManager\ThumbnailMaker;
use App\MangaBundle\Controller\ApiFilesController as MangaApiFilesController;
use App\VideosBundle\Controller\ApiFilesController as VideosApiFilesController;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\Voter\RoleHierarchyVoter;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * FileManagerTrait across all the controllers that mount it (Books, Anime series, Anime films, Manga, Videos):
 * - every non-GET route (found by reflection, so a new write action without the guard makes the suite fail) refuses a
 *   regular user of the site with AccessDeniedException and leaves the disk untouched, and works for its admin (the
 *   actions of OpenedFilesTrait write no file: FileManagerOpenedFilesTest);
 * - every route answers 503 when the root folder is missing, and none creates it.
 *
 * Books is also tried action by action: an admin can write, a regular user keeps read access. The paths and names the
 * routes accept are tried by CoreBundle's FileManagerConfinementTest.
 */
class ApiFilesControllerTest extends TestCase
{
    private const array ROLE_HIERARCHY = [
        'ROLE_ADMIN_BOOKS' => ['ROLE_USER_BOOKS'],
        'ROLE_USER_BOOKS' => ['ROLE_USER'],
        'ROLE_ADMIN_ANIME' => ['ROLE_USER_ANIME'],
        'ROLE_USER_ANIME' => ['ROLE_USER'],
        'ROLE_ADMIN_MANGA' => ['ROLE_USER_MANGA'],
        'ROLE_USER_MANGA' => ['ROLE_USER'],
        'ROLE_ADMIN_VIDEOS' => ['ROLE_USER_VIDEOS'],
        'ROLE_USER_VIDEOS' => ['ROLE_USER'],
    ];

    private const string UPLOAD = '0123456789abcdef0123456789abcdef';

    private string $tempDir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/books-fm-test-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    /**
     * Seeds a fresh library root with folders and files ready for every write action to mutate if allowed.
     */
    private function createFixtureRoot(string $name): string
    {
        $root = $this->tempDir . '/' . $name;
        $this->fs->mkdir([$root . '/existing-folder', $root . '/target-folder']);
        $this->fs->dumpFile($root . '/note.txt', "original content\n");
        $this->fs->dumpFile($root . '/existing-folder/nested.txt', 'nested');
        $this->fs->dumpFile($root . '/saga.zip', 'opened by the worker');
        // A file being uploaded in parts, for the cancellation
        $this->fs->dumpFile($root . '/.fm-uploads/' . self::UPLOAD, 'first part');

        return $root;
    }

    /**
     * Recursive snapshot of every directory and file (with its bytes) under $root.
     *
     * @return array<string, string|null> relative path => file bytes, or null for directories
     */
    private function snapshot(string $root): array
    {
        $entries = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $relative = substr($item->getPathname(), strlen($root) + 1);
            $entries[$relative] = $item->isDir() ? null : (string) file_get_contents($item->getPathname());
        }
        ksort($entries);

        return $entries;
    }

    /**
     * Builds a controller container with a real AuthorizationChecker obeying the project's role hierarchy.
     *
     * @param list<string> $roles
     */
    private function containerWithRoles(array $roles): Container
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('test@example.com', null, $roles), 'main', $roles));

        $authorizationChecker = new AuthorizationChecker(
            $tokenStorage,
            new AccessDecisionManager([new RoleHierarchyVoter(new RoleHierarchy(self::ROLE_HIERARCHY))]),
        );

        $container = new Container();
        $container->set('security.authorization_checker', $authorizationChecker);

        return $container;
    }

    /**
     * @param list<string> $roles
     */
    private function booksController(string $root, array $roles): BooksApiFilesController
    {
        $controller = new BooksApiFilesController();
        $controller->setLibrary((new Library())->setName('Test library')->setBasePath($root));
        $controller->setOpenedFiles(new InMemoryOpenedFileRepository());
        $controller->setFileTags($this->fileTags($controller));
        $controller->setContainer($this->containerWithRoles($roles));

        return $controller;
    }

    /**
     * The file manager has one tag, whose id is 1.
     */
    private function fileTags(AbstractController $controller): FileTags
    {
        $tags = new InMemoryFileTagRepository();
        $tags->add(new \ReflectionMethod($controller, 'getFileManagerKey')->invoke($controller), 'Old', FileTagColor::Blue);

        return $tags->service();
    }

    /**
     * @return iterable<string, array{class-string<AbstractController>, string, string}> controller, regular role, admin role
     */
    public static function fileManagers(): iterable
    {
        yield 'Books' => [BooksApiFilesController::class, 'ROLE_USER_BOOKS', 'ROLE_ADMIN_BOOKS'];
        yield 'Anime series' => [AnimeApiFilesController::class, 'ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME'];
        yield 'Anime films' => [AnimeApiFilmFilesController::class, 'ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME'];
        yield 'Manga' => [MangaApiFilesController::class, 'ROLE_USER_MANGA', 'ROLE_ADMIN_MANGA'];
        yield 'Videos' => [VideosApiFilesController::class, 'ROLE_USER_VIDEOS', 'ROLE_ADMIN_VIDEOS'];
    }

    /**
     * @param class-string<AbstractController> $controllerClass
     */
    private function controller(string $controllerClass, string $root, string $role): AbstractController
    {
        if ($controllerClass === BooksApiFilesController::class) {
            return $this->booksController($root, [$role]);
        }
        $controller = match ($controllerClass) {
            AnimeApiFilesController::class => new AnimeApiFilesController($root),
            AnimeApiFilmFilesController::class => new AnimeApiFilmFilesController(new LibraryRoots($this->tempDir, $root)),
            MangaApiFilesController::class => new MangaApiFilesController(),
            VideosApiFilesController::class => new VideosApiFilesController($root),
        };
        if ($controller instanceof MangaApiFilesController) {
            $controller->setLibrary(MangaFixture::library(folder: $root));
        }
        $controller->setOpenedFiles(new InMemoryOpenedFileRepository());
        $controller->setFileTags($this->fileTags($controller));
        $controller->setContainer($this->containerWithRoles([$role]));

        return $controller;
    }

    /**
     * Finds every public action on $controllerClass whose #[Route] accepts any method other than GET (or HEAD), without
     * the ones that write only the rows of the user who asks.
     *
     * @param class-string<AbstractController> $controllerClass
     *
     * @return list<string>
     */
    private static function nonGetRouteActions(string $controllerClass): array
    {
        $actions = [];
        foreach ((new \ReflectionClass($controllerClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (method_exists(OpenedFilesTrait::class, $method->getName())) {
                continue;
            }
            foreach ($method->getAttributes(Route::class) as $attribute) {
                /** @var Route $route */
                $route = $attribute->newInstance();
                $methods = array_map('strtoupper', $route->methods);
                if ($methods === [] || array_diff($methods, ['GET', 'HEAD']) !== []) {
                    $actions[] = $method->getName();
                    break;
                }
            }
        }
        sort($actions);

        return $actions;
    }

    /**
     * Builds a valid request for each known write action of FileManagerTrait so that an unguarded call would actually
     * mutate the seeded fixture folder. Any future unknown non-GET action gets an empty POST request.
     */
    private function writeRequestFor(string $method): Request
    {
        return match ($method) {
            'fmMakeFolder' => Request::create('/make-folder', 'POST', ['id' => '/', 'name' => 'created-folder']),
            'fmMakeFile' => Request::create('/make-file', 'POST', ['id' => '/', 'name' => 'created.txt']),
            'fmTextPost' => Request::create('/text', 'POST', ['id' => '/note.txt', 'content' => 'overwritten']),
            'fmRenameFolder' => Request::create('/rename-folder', 'POST', ['id' => '/existing-folder', 'name' => 'renamed-folder']),
            'fmRenameFile' => Request::create('/rename-file', 'POST', ['id' => '/note.txt', 'name' => 'renamed.txt']),
            'fmPaste' => Request::create('/paste', 'POST', ['action' => 'move', 'files' => ['/note.txt'], 'to' => '/target-folder']),
            'fmExtract' => Request::create('/extract', 'POST', ['id' => '/saga.zip']),
            'fmDeleteFolder' => Request::create('/delete-folder', 'POST', ['id' => '/existing-folder']),
            'fmDeleteFile' => Request::create('/delete-file', 'POST', ['id' => '/note.txt']),
            'fmUpload' => $this->uploadRequest(),
            'fmUploadPart' => $this->uploadRequest(['upload' => str_repeat('a', 32), 'offset' => '0', 'size' => '14']),
            'fmUploadCancel' => Request::create('/upload-cancel', 'POST', ['upload' => self::UPLOAD, 'original_path' => 'note.txt']),
            'fmChangeTags' => Request::create('/tags/change', 'POST', ['files' => ['/note.txt', '/existing-folder'], 'add' => ['New']]),
            'fmEditTag' => Request::create('/tags/edit', 'POST', ['tag' => 1, 'name' => 'Renamed', 'color' => 'red']),
            'fmDeleteTag' => Request::create('/tags/delete', 'POST', ['tag' => 1]),
            default => Request::create('/unknown', 'POST'),
        };
    }

    /**
     * The arguments of a write action: its request, then the services it asks for.
     *
     * @return list<object>
     */
    private function writeArgumentsFor(string $method, ?Request $request = null): array
    {
        $request ??= $this->writeRequestFor($method);

        return match ($method) {
            'fmPaste' => [$request, new FileMover(new LockFactory(new InMemoryStore()), new InMemoryOpenedFileRepository(), new InMemoryFileTagRepository()->service(), new NullLogger()), new PasteProgress(new ArrayAdapter()), new MessageBus()],
            'fmExtract' => [$request, new ExtractProgress(new ArrayAdapter()), new MessageBus()],
            'fmUpload', 'fmUploadPart' => [$request, new LockFactory(new InMemoryStore())],
            default => [$request],
        };
    }

    /**
     * @param array<string, string> $part
     */
    private function uploadRequest(array $part = []): Request
    {
        $source = $this->tempDir . '/upload-source-' . bin2hex(random_bytes(4)) . '.txt';
        $this->fs->dumpFile($source, 'uploaded bytes');

        return Request::create(
            '/upload?id=/',
            'POST',
            ['original_path' => 'uploaded.txt', ...$part],
            [],
            ['file' => new UploadedFile($source, 'uploaded.txt', 'text/plain', null, true)],
        );
    }

    /**
     * @param class-string<AbstractController> $controllerClass
     */
    #[DataProvider('fileManagers')]
    public function testNonGetActionsAreDeniedToRegularUsersAndLeaveDiskUntouched(string $controllerClass, string $userRole, string $adminRole): void
    {
        $actions = self::nonGetRouteActions($controllerClass);
        $this->assertGreaterThanOrEqual(11, count($actions), 'Expected at least the 11 FileManagerTrait write actions.');

        foreach ($actions as $action) {
            $root = $this->createFixtureRoot('user-' . $action);
            $before = $this->snapshot($root);
            $controller = $this->controller($controllerClass, $root, $userRole);

            try {
                $controller->{$action}(...$this->writeArgumentsFor($action));
                $this->fail(sprintf('%s::%s() must throw AccessDeniedException for %s without %s.', $controllerClass, $action, $userRole, $adminRole));
            } catch (AccessDeniedException) {
            }

            $this->assertSame(
                $before,
                $this->snapshot($root),
                sprintf('%s::%s() must not modify the folder on disk when access is denied.', $controllerClass, $action),
            );
        }
    }

    /**
     * @param class-string<AbstractController> $controllerClass
     */
    #[DataProvider('fileManagers')]
    public function testNonGetActionsWorkForAdmins(string $controllerClass, string $userRole, string $adminRole): void
    {
        foreach (self::nonGetRouteActions($controllerClass) as $action) {
            $root = $this->createFixtureRoot('admin-' . $action);
            $before = $this->snapshot($root);

            $response = $this->controller($controllerClass, $root, $adminRole)->{$action}(...$this->writeArgumentsFor($action));

            $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), sprintf('%s::%s() must work for %s.', $controllerClass, $action, $adminRole));
            if ($action === 'fmExtract' || method_exists(FileTagsTrait::class, $action)) {
                $this->assertSame($before, $this->snapshot($root), sprintf('%s::%s() writes in the database, or asks the worker.', $controllerClass, $action));
            } else {
                $this->assertNotSame($before, $this->snapshot($root), sprintf('%s::%s() did nothing.', $controllerClass, $action));
            }
        }
    }

    /**
     * @param class-string<AbstractController> $controllerClass
     */
    #[DataProvider('fileManagers')]
    public function testAMissingRootIsUnavailableAndNeverCreated(string $controllerClass, string $userRole, string $adminRole): void
    {
        $root = $this->tempDir . '/unmounted/library';
        $read = Request::create('/', 'GET', ['id' => '/']);
        $calls = [
            'fmFolders' => [$read],
            'fmFiles' => [$read],
            'fmInfo' => [$read, new FileMetadataReader()],
            'fmMeta' => [$read, new FileMetadataReader()],
            'fmDirect' => [$read],
            'fmPreview' => [$read],
            'fmThumbnail' => [$read, $this->createStub(ThumbnailMaker::class)],
            'fmTextGet' => [$read],
            'fmTags' => [],
        ];
        foreach (self::nonGetRouteActions($controllerClass) as $action) {
            $calls[$action] = $this->writeArgumentsFor($action);
        }

        foreach ($calls as $action => $arguments) {
            try {
                $this->controller($controllerClass, $root, $adminRole)->{$action}(...$arguments);
                $this->fail(sprintf('%s::%s() must answer 503 without its root folder.', $controllerClass, $action));
            } catch (FileManagerException $e) {
                $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $e->getStatusCode());
                $this->assertStringContainsString('is its disk mounted?', $e->getMessage());
                $this->assertStringNotContainsString($this->tempDir, $e->getMessage(), 'The message must not show the path of the server.');
            }
            $this->assertDirectoryDoesNotExist($this->tempDir . '/unmounted', sprintf('%s::%s() created the root folder.', $controllerClass, $action));
        }
    }

    public function testBooksAdminCanPerformWriteActions(): void
    {
        $root = $this->createFixtureRoot('books-admin');
        $controller = $this->booksController($root, ['ROLE_ADMIN_BOOKS']);

        $makeFolder = $controller->fmMakeFolder(Request::create('/make-folder', 'POST', ['id' => '/', 'name' => 'Saga']));
        $this->assertSame(Response::HTTP_OK, $makeFolder->getStatusCode());
        $this->assertDirectoryExists($root . '/Saga');

        $makeFile = $controller->fmMakeFile(Request::create('/make-file', 'POST', ['id' => '/Saga', 'name' => 'readme.txt']));
        $this->assertSame(Response::HTTP_OK, $makeFile->getStatusCode());
        $this->assertFileExists($root . '/Saga/readme.txt');

        $saveText = $controller->fmTextPost(Request::create('/text', 'POST', ['id' => '/Saga/readme.txt', 'content' => 'updated text']));
        $this->assertSame(Response::HTTP_OK, $saveText->getStatusCode());
        $this->assertSame('updated text', file_get_contents($root . '/Saga/readme.txt'));

        $renameFile = $controller->fmRenameFile(Request::create('/rename-file', 'POST', ['id' => '/Saga/readme.txt', 'name' => 'info.txt']));
        $this->assertSame(Response::HTTP_OK, $renameFile->getStatusCode());
        $this->assertFileDoesNotExist($root . '/Saga/readme.txt');
        $this->assertSame('updated text', file_get_contents($root . '/Saga/info.txt'));

        $renameFolder = $controller->fmRenameFolder(Request::create('/rename-folder', 'POST', ['id' => '/Saga', 'name' => 'Series']));
        $this->assertSame(Response::HTTP_OK, $renameFolder->getStatusCode());
        $this->assertDirectoryDoesNotExist($root . '/Saga');
        $this->assertDirectoryExists($root . '/Series');

        // A copy is done by the worker (CoreBundle's FileManagerPasteTest)
        $move = $controller->fmPaste(...$this->writeArgumentsFor('fmPaste', Request::create('/paste', 'POST', ['action' => 'move', 'files' => ['/Series/info.txt'], 'to' => '/existing-folder'])));
        $this->assertSame(Response::HTTP_OK, $move->getStatusCode());
        $this->assertFileDoesNotExist($root . '/Series/info.txt');
        $this->assertFileExists($root . '/existing-folder/info.txt');

        $upload = $controller->fmUpload(...$this->writeArgumentsFor('fmUpload'));
        $this->assertSame(Response::HTTP_OK, $upload->getStatusCode());
        $this->assertSame('uploaded bytes', file_get_contents($root . '/uploaded.txt'));

        $deleteFile = $controller->fmDeleteFile(Request::create('/delete-file', 'POST', ['id' => '/uploaded.txt']));
        $this->assertSame(Response::HTTP_OK, $deleteFile->getStatusCode());
        $this->assertFileDoesNotExist($root . '/uploaded.txt');

        $deleteFolder = $controller->fmDeleteFolder(Request::create('/delete-folder', 'POST', ['id' => '/Series']));
        $this->assertSame(Response::HTTP_OK, $deleteFolder->getStatusCode());
        $this->assertDirectoryDoesNotExist($root . '/Series');
    }

    public function testBooksRegularUserCanStillReadFoldersFilesAndText(): void
    {
        $root = $this->createFixtureRoot('books-read');
        $controller = $this->booksController($root, ['ROLE_USER_BOOKS']);

        $folders = $controller->fmFolders(Request::create('/folders', 'GET', ['id' => '/']));
        $this->assertSame(Response::HTTP_OK, $folders->getStatusCode());
        $folderTitles = array_column(json_decode((string) $folders->getContent(), true, 512, JSON_THROW_ON_ERROR), 'title');
        $this->assertSame(['existing-folder', 'target-folder'], $folderTitles);

        $files = $controller->fmFiles(Request::create('/files', 'GET', ['id' => '/']));
        $this->assertSame(Response::HTTP_OK, $files->getStatusCode());
        $itemTitles = array_column(json_decode((string) $files->getContent(), true, 512, JSON_THROW_ON_ERROR), 'title');
        $this->assertContains('note.txt', $itemTitles);
        $this->assertContains('existing-folder', $itemTitles);

        $text = $controller->fmTextGet(Request::create('/text', 'GET', ['id' => '/note.txt']));
        $this->assertSame(Response::HTTP_OK, $text->getStatusCode());
        $this->assertSame("original content\n", $text->getContent());

        $direct = $controller->fmDirect(Request::create('/direct', 'GET', ['id' => '/note.txt']));
        $this->assertInstanceOf(BinaryFileResponse::class, $direct);

        $preview = $controller->fmPreview(Request::create('/preview', 'GET', ['id' => '/note.txt']));
        $this->assertInstanceOf(BinaryFileResponse::class, $preview);

        $info = $controller->fmInfo(Request::create('/info', 'GET'), new FileMetadataReader());
        $this->assertSame(Response::HTTP_OK, $info->getStatusCode());
    }
}
