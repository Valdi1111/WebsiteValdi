<?php

namespace App\Tests\BooksBundle\Controller;

use App\AnimeBundle\Controller\ApiFilesController as AnimeApiFilesController;
use App\AnimeBundle\Controller\ApiFilmFilesController as AnimeApiFilmFilesController;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\BooksBundle\Controller\ApiFilesController as BooksApiFilesController;
use App\BooksBundle\Entity\Library;
use App\CoreBundle\Service\FileManager\FileMetadataReader;
use App\VideosBundle\Controller\ApiFilesController as VideosApiFilesController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
 * FileManagerTrait write-role enforcement across all controllers that mount it:
 * - Books: every non-GET route (found by reflection, so a new write action without the guard makes the suite fail)
 *   refuses a regular books user (ROLE_USER_BOOKS without ROLE_ADMIN_BOOKS) with AccessDeniedException and leaves
 *   the disk untouched; a books admin (ROLE_ADMIN_BOOKS) can write; a regular user keeps read access;
 * - Anime series, Anime films and Videos: the same reflection sweep refuses nothing, locking in that their behaviour
 *   does not change.
 */
class ApiFilesControllerTest extends TestCase
{
    private const array ROLE_HIERARCHY = [
        'ROLE_ADMIN_BOOKS' => ['ROLE_USER_BOOKS'],
        'ROLE_USER_BOOKS' => ['ROLE_USER'],
        'ROLE_USER_ANIME' => ['ROLE_USER'],
        'ROLE_USER_VIDEOS' => ['ROLE_USER'],
    ];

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
        $controller->setContainer($this->containerWithRoles($roles));

        return $controller;
    }

    /**
     * Finds every public action on $controllerClass whose #[Route] accepts any method other than GET (or HEAD).
     *
     * @param class-string<AbstractController> $controllerClass
     *
     * @return list<string>
     */
    private static function nonGetRouteActions(string $controllerClass): array
    {
        $actions = [];
        foreach ((new \ReflectionClass($controllerClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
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
            'fmCopy' => Request::create('/copy', 'POST', ['id' => '/note.txt', 'to' => '/target-folder']),
            'fmMove' => Request::create('/move', 'POST', ['id' => '/note.txt', 'to' => '/target-folder']),
            'fmDeleteFolder' => Request::create('/delete-folder', 'POST', ['id' => '/existing-folder']),
            'fmDeleteFile' => Request::create('/delete-file', 'POST', ['id' => '/note.txt']),
            'fmUpload' => $this->uploadRequest(),
            default => Request::create('/unknown', 'POST'),
        };
    }

    private function uploadRequest(): Request
    {
        $source = $this->tempDir . '/upload-source-' . bin2hex(random_bytes(4)) . '.txt';
        $this->fs->dumpFile($source, 'uploaded bytes');

        return Request::create(
            '/upload?id=/',
            'POST',
            ['original_path' => 'uploaded.txt'],
            [],
            ['file' => new UploadedFile($source, 'uploaded.txt', 'text/plain', null, true)],
        );
    }

    public function testBooksNonGetActionsAreDeniedToRegularUsersAndLeaveDiskUntouched(): void
    {
        $actions = self::nonGetRouteActions(BooksApiFilesController::class);
        $this->assertGreaterThanOrEqual(10, count($actions), 'Expected at least the 10 FileManagerTrait write actions.');

        foreach ($actions as $action) {
            $root = $this->createFixtureRoot('books-user-' . $action);
            $before = $this->snapshot($root);
            $controller = $this->booksController($root, ['ROLE_USER_BOOKS']);

            try {
                $controller->{$action}($this->writeRequestFor($action));
                $this->fail(sprintf('Books %s() must throw AccessDeniedException for ROLE_USER_BOOKS without ROLE_ADMIN_BOOKS.', $action));
            } catch (AccessDeniedException) {
            }

            $this->assertSame(
                $before,
                $this->snapshot($root),
                sprintf('Books %s() must not modify the library folder on disk when access is denied.', $action),
            );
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

        $copy = $controller->fmCopy(Request::create('/copy', 'POST', ['id' => '/Series/info.txt', 'to' => '/target-folder']));
        $this->assertSame(Response::HTTP_OK, $copy->getStatusCode());
        $this->assertSame('updated text', file_get_contents($root . '/target-folder/info.txt'));

        $move = $controller->fmMove(Request::create('/move', 'POST', ['id' => '/Series/info.txt', 'to' => '/existing-folder']));
        $this->assertSame(Response::HTTP_OK, $move->getStatusCode());
        $this->assertFileDoesNotExist($root . '/Series/info.txt');
        $this->assertFileExists($root . '/existing-folder/info.txt');

        $upload = $controller->fmUpload($this->uploadRequest());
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

    /**
     * @return iterable<string, array{class-string<AbstractController>, string}>
     */
    public static function unchangedControllers(): iterable
    {
        yield 'Anime series' => [AnimeApiFilesController::class, 'ROLE_USER_ANIME'];
        yield 'Anime films' => [AnimeApiFilmFilesController::class, 'ROLE_USER_ANIME'];
        yield 'Videos' => [VideosApiFilesController::class, 'ROLE_USER_VIDEOS'];
    }

    /**
     * @param class-string<AbstractController> $controllerClass
     */
    #[DataProvider('unchangedControllers')]
    public function testOtherFileManagerControllersKeepWriteAccessForRegularUsers(string $controllerClass, string $role): void
    {
        $actions = self::nonGetRouteActions($controllerClass);
        $this->assertGreaterThanOrEqual(10, count($actions));

        foreach ($actions as $action) {
            $root = $this->createFixtureRoot('unchanged-' . md5($controllerClass . ':' . $action));
            $controller = match ($controllerClass) {
                AnimeApiFilesController::class => new AnimeApiFilesController($root),
                AnimeApiFilmFilesController::class => new AnimeApiFilmFilesController(new LibraryRoots($this->tempDir, $root)),
                VideosApiFilesController::class => new VideosApiFilesController($root),
            };
            $controller->setContainer($this->containerWithRoles([$role]));

            $response = $controller->{$action}($this->writeRequestFor($action));
            $this->assertSame(
                Response::HTTP_OK,
                $response->getStatusCode(),
                sprintf('%s::%s() must remain writable for %s.', $controllerClass, $action, $role),
            );
        }
    }
}
