<?php

namespace App\Tests\CoreBundle\Controller;

use App\AnimeBundle\Controller\ApiFilesController as AnimeApiFilesController;
use App\AnimeBundle\Controller\ApiFilmFilesController as AnimeApiFilmFilesController;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\BooksBundle\Controller\ApiFilesController as BooksApiFilesController;
use App\BooksBundle\Entity\Library;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Repository\OpenedFileRepository;
use App\CoreBundle\Service\FileManager\FileTags;
use App\MangaBundle\Controller\ApiFilesController as MangaApiFilesController;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use App\Tests\MangaBundle\MangaFixture;
use App\VideosBundle\Controller\ApiFilesController as VideosApiFilesController;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * OpenedFilesTrait: what the file managers remember about the files each user opened, through HTTP on the videos host.
 * The paths it refuses are tried by FileManagerConfinementTest.
 */
class FileManagerOpenedFilesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ENV = 'VIDEOS_BASE_FOLDER';

    private string $root;
    private InMemoryOpenedFileRepository $openedFiles;

    /** @var array{server: mixed, env: mixed} */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/file-manager-opened-' . bin2hex(random_bytes(4));
        $this->previousEnv = ['server' => $_SERVER[self::ENV] ?? null, 'env' => $_ENV[self::ENV] ?? null];
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $this->root;
        foreach (['/a.mkv', '/show/01.mkv', '/show/02.mkv', '/show/extra/03.mkv', '/show 2/01.mkv', '/other/x.txt'] as $file) {
            (new Filesystem())->dumpFile($this->root . $file, 'video');
        }
        $this->openedFiles = new InMemoryOpenedFileRepository();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove($this->root);
        foreach (['server' => '_SERVER', 'env' => '_ENV'] as $key => $global) {
            if ($this->previousEnv[$key] === null) {
                unset($GLOBALS[$global][self::ENV]);
            } else {
                $GLOBALS[$global][self::ENV] = $this->previousEnv[$key];
            }
        }
    }

    private function client(string $role = 'ROLE_USER_VIDEOS'): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(OpenedFileRepository::class, $this->openedFiles);
        static::getContainer()->set(FileTags::class, new InMemoryFileTagRepository()->service());
        $this->logIn($client, $this->createUser(['ROLE_USER', 'ROLE_USER_VIDEOS', $role]));

        return $client;
    }

    private static function user(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    private function get(KernelBrowser $client, string $route, array $values = []): array
    {
        $client->request('GET', self::url('videos.domain_name', '/api/files' . $route), $values);
        self::assertResponseIsSuccessful();

        return self::jsonResponse($client);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function post(KernelBrowser $client, string $route, array $values = []): int
    {
        $client->jsonRequest('POST', self::url('videos.domain_name', '/api/files' . $route), $values);

        return $client->getResponse()->getStatusCode();
    }

    /**
     * @return list<string> the paths remembered, in the order they were saved
     */
    private function paths(): array
    {
        return array_column($this->openedFiles->rows, 'path');
    }

    public function testAVideoIsResumedFromItsLastPosition(): void
    {
        $client = $this->client();
        self::assertSame(['position' => null, 'duration' => null], $this->get($client, '/position', ['id' => '/a.mkv']));

        self::assertSame(200, $this->post($client, '/position', ['id' => '/a.mkv', 'position' => 12, 'duration' => 1440]));
        self::assertSame(200, $this->post($client, '/position', ['id' => 'a.mkv', 'position' => 754, 'duration' => 1440]));

        self::assertSame(['position' => 754, 'duration' => 1440], $this->get($client, '/position', ['id' => '/a.mkv']));
        self::assertSame(['/a.mkv'], $this->paths());
    }

    public function testAFolderGivesThePositionsOfItsOwnFiles(): void
    {
        $client = $this->client();
        foreach (['/a.mkv', '/show/01.mkv', '/show/extra/03.mkv', '/show 2/01.mkv'] as $second => $path) {
            $this->openedFiles->savePosition(self::user(42), 'videos', $path, $second, 100);
        }

        self::assertSame([['id' => '/show/01.mkv', 'position' => 1, 'duration' => 100]], $this->get($client, '/positions', ['id' => '/show/']));
        self::assertSame([['id' => '/a.mkv', 'position' => 0, 'duration' => 100]], $this->get($client, '/positions', ['id' => '/']));
    }

    public function testAUserSeesOnlyTheirOwnPositionsInThisFileManager(): void
    {
        $this->openedFiles->savePosition(self::user(7), 'videos', '/a.mkv', 10, 100);
        $this->openedFiles->savePosition(self::user(42), 'anime', '/a.mkv', 20, 100);

        $client = $this->client();
        self::assertSame(['position' => null, 'duration' => null], $this->get($client, '/position', ['id' => '/a.mkv']));
        self::assertSame([], $this->get($client, '/positions', ['id' => '/']));

        self::assertSame(200, $this->post($client, '/position', ['id' => '/a.mkv', 'position' => 30, 'duration' => 100]));
        self::assertSame(['position' => 10, 'duration' => 100], $this->openedFiles->findPosition(self::user(7), 'videos', '/a.mkv'));
    }

    public function testAPositionThatCannotBeIsRefused(): void
    {
        $client = $this->client();
        foreach ([[-1, 100], [101, 100], [0, 0], [1, null], ['x', 100]] as [$position, $duration]) {
            self::assertSame(400, $this->post($client, '/position', ['id' => '/a.mkv', 'position' => $position, 'duration' => $duration]));
        }
        // Renamed or deleted while it was played
        self::assertSame(409, $this->post($client, '/position', ['id' => '/gone.mkv', 'position' => 1, 'duration' => 100]));
        self::assertSame(409, $this->post($client, '/position', ['id' => '/show', 'position' => 1, 'duration' => 100]));
        self::assertSame([], $this->openedFiles->rows);
    }

    public function testTheRecentFilesAreTheNewestFirstWithTheirPositions(): void
    {
        $client = $this->client();
        self::assertSame([], $this->get($client, '/recent'));

        self::assertSame(200, $this->post($client, '/position', ['id' => '/show/01.mkv', 'position' => 5, 'duration' => 100]));
        self::assertSame(200, $this->post($client, '/recent', ['id' => '/other/x.txt']));
        self::assertSame(200, $this->post($client, '/recent', ['id' => '/a.mkv']));
        // Opened again, in a tab: it keeps the position it had
        self::assertSame(200, $this->post($client, '/recent', ['id' => '/show/01.mkv']));

        $recent = $this->get($client, '/recent');
        self::assertSame(['/show/01.mkv', '/a.mkv', '/other/x.txt'], array_column($recent, 'id'));
        self::assertSame([5, null, null], array_column($recent, 'position'));
        self::assertSame([100, null, null], array_column($recent, 'duration'));
        self::assertSame('2026-12-26T20:00:00', substr($recent[0]['opened_at'], 0, 19));
        // The entry of the listings without its tags, with what is remembered about it
        self::assertSame(array_diff_key($this->get($client, '/files', ['id' => '/show'])[1], ['tags' => 0]), array_diff_key($recent[0], ['position' => 0, 'duration' => 0, 'opened_at' => 0]));
        // Never played
        self::assertSame(['position' => null, 'duration' => null], $this->get($client, '/position', ['id' => '/a.mkv']));
    }

    public function testTheRecentFilesLeaveOutWhatIsNoLongerThere(): void
    {
        $outside = $this->root . '-outside';
        (new Filesystem())->dumpFile($outside . '/secret.txt', 'secret');
        symlink($outside, $this->root . '/link');
        foreach (['/a.mkv', '/gone.mkv', '/show', '/link/secret.txt', '/gone/01.mkv'] as $path) {
            $this->openedFiles->saveOpened(self::user(42), 'videos', $path);
        }
        try {
            self::assertSame(['/a.mkv'], array_column($this->get($this->client(), '/recent'), 'id'));
        } finally {
            (new Filesystem())->remove($outside);
        }
        // Nothing is deleted: the file may come back
        self::assertCount(5, $this->paths());
    }

    public function testTheRecentFilesAreAtMostFifty(): void
    {
        for ($i = 1; $i <= 60; ++$i) {
            touch($this->root . "/other/$i.txt");
            $this->openedFiles->saveOpened(self::user(42), 'videos', "/other/$i.txt");
            $this->openedFiles->saveOpened(self::user(42), 'videos', "/gone/$i.txt");
        }

        $ids = array_column($this->get($this->client(), '/recent'), 'id');
        self::assertCount(50, $ids);
        self::assertSame(['/other/60.txt', '/other/11.txt'], [$ids[0], $ids[49]]);
    }

    public function testAUserRemovesOnlyTheirOwnRecentFiles(): void
    {
        foreach ([[7, 'videos'], [42, 'anime'], [42, 'videos']] as [$id, $fileManager]) {
            $this->openedFiles->savePosition(self::user($id), $fileManager, '/a.mkv', 10, 100);
            $this->openedFiles->saveOpened(self::user($id), $fileManager, '/show/01.mkv');
            $this->openedFiles->saveOpened(self::user($id), $fileManager, '/gone.mkv');
        }

        $client = $this->client();
        self::assertSame(200, $this->post($client, '/recent/remove', ['id' => '/a.mkv']));
        self::assertSame(['/show/01.mkv'], array_column($this->get($client, '/recent'), 'id'));
        self::assertSame(['position' => null, 'duration' => null], $this->get($client, '/position', ['id' => '/a.mkv']));

        self::assertSame(200, $this->post($client, '/recent/clear'));
        self::assertSame([], $this->get($client, '/recent'));
        self::assertSame([[7, 'videos'], [42, 'anime']], array_values(array_unique(array_map(static fn (array $row): array => [$row['user'], $row['fileManager']], $this->openedFiles->rows), SORT_REGULAR)));
        self::assertCount(6, $this->openedFiles->rows);
    }

    public function testWhatIsRememberedFollowsTheFilesOfTheFileManagerForEveryUser(): void
    {
        foreach (['/a.mkv', '/show/01.mkv', '/show/extra/03.mkv', '/show 2/01.mkv'] as $path) {
            $this->openedFiles->savePosition(self::user(7), 'videos', $path, 10, 100);
        }
        // The same path in another file manager
        $this->openedFiles->savePosition(self::user(7), 'anime', '/show/01.mkv', 10, 100);

        $client = $this->client('ROLE_ADMIN_VIDEOS');
        self::assertSame(200, $this->post($client, '/rename-file', ['id' => '/a.mkv', 'name' => 'b.mkv']));
        self::assertSame(['/b.mkv', '/show/01.mkv', '/show/extra/03.mkv', '/show 2/01.mkv', '/show/01.mkv'], $this->paths());

        self::assertSame(200, $this->post($client, '/paste', ['action' => 'move', 'files' => ['/b.mkv'], 'to' => '/show/']));
        self::assertSame('/show/b.mkv', $this->paths()[0]);

        self::assertSame(200, $this->post($client, '/rename-folder', ['id' => '/show/', 'name' => 'Show']));
        self::assertSame(['/Show/b.mkv', '/Show/01.mkv', '/Show/extra/03.mkv', '/show 2/01.mkv', '/show/01.mkv'], $this->paths());

        self::assertSame(200, $this->post($client, '/delete-file', ['id' => '/Show/01.mkv']));
        self::assertSame(200, $this->post($client, '/delete-folder', ['id' => '/Show/extra/']));
        self::assertSame(['/Show/b.mkv', '/show 2/01.mkv', '/show/01.mkv'], $this->paths());
    }

    public function testARefusedChangeKeepsWhatIsRemembered(): void
    {
        $this->openedFiles->savePosition(self::user(7), 'videos', '/a.mkv', 10, 100);

        $client = $this->client('ROLE_ADMIN_VIDEOS');
        self::assertSame(409, $this->post($client, '/rename-file', ['id' => '/a.mkv', 'name' => 'show']));
        self::assertSame(200, $this->post($client, '/rename-file', ['id' => '/a.mkv', 'name' => 'a.mkv']));
        self::assertSame(200, $this->post($client, '/paste', ['action' => 'move', 'files' => ['/a.mkv'], 'to' => '/']));
        self::assertSame(['/a.mkv'], $this->paths());
    }

    public function testAMissingRootIsUnavailable(): void
    {
        $this->openedFiles->savePosition(self::user(42), 'videos', '/a.mkv', 10, 100);
        (new Filesystem())->remove($this->root);

        $client = $this->client();
        foreach (['/position?id=/a.mkv', '/positions?id=/', '/recent'] as $route) {
            $client->request('GET', self::url('videos.domain_name', '/api/files' . $route));
            self::assertResponseStatusCodeSame(503, $route);
        }
        foreach (['/position', '/recent', '/recent/remove'] as $route) {
            self::assertSame(503, $this->post($client, $route, ['id' => '/a.mkv', 'position' => 20, 'duration' => 100]), $route);
        }
        self::assertSame([10], array_column($this->openedFiles->rows, 'position'));
    }

    /**
     * Calls a method of each file manager: videos, series, films, books, manga.
     *
     * @return list<mixed>
     */
    private function askEveryFileManager(string $method): array
    {
        $library = (new Library())->setName('Light Novel')->setBasePath($this->root);
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 4);
        $books = new BooksApiFilesController();
        $books->setLibrary($library);
        $manga = new MangaApiFilesController();
        $manga->setLibrary(MangaFixture::library(4, $this->root));

        return array_map(
            static fn (object $controller): mixed => (new \ReflectionMethod($controller, $method))->invoke($controller),
            [
                new VideosApiFilesController($this->root),
                new AnimeApiFilesController($this->root),
                new AnimeApiFilmFilesController(new LibraryRoots($this->root, $this->root)),
                $books,
                $manga,
            ],
        );
    }

    public function testEveryFileManagerHasItsOwnKey(): void
    {
        // Written in the database: a key that changes loses what was remembered
        self::assertSame(['videos', 'anime', 'anime_films', 'books:4', 'manga:4'], $this->askEveryFileManager('getFileManagerKey'));
    }

    /**
     * What the worker copies is in the panel of the site, with a link to the folder.
     */
    public function testEveryFileManagerKnowsItsSiteAndItsPage(): void
    {
        self::assertSame([ActivitySite::Videos, ActivitySite::Anime, ActivitySite::Anime, ActivitySite::Books, ActivitySite::Manga], $this->askEveryFileManager('getFileManagerSite'));
        self::assertSame(['/files', '/files/series', '/files/films', '/libraries/4/files', '/libraries/4/files'], $this->askEveryFileManager('getFileManagerAddress'));
        self::assertSame([null, null, null, ['id' => 4, 'name' => 'Light Novel'], ['id' => 4, 'name' => 'Manga']], $this->askEveryFileManager('getFileManagerLibrary'));
    }
}
