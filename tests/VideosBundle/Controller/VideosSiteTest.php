<?php

namespace App\Tests\VideosBundle\Controller;

use App\CoreBundle\Repository\OpenedFileRepository;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The videos site through HTTP: who opens the pages and the API with the roles as they are in the database (an admin has
 * only ROLE_ADMIN_VIDEOS), what a user and an admin may do, the listing and the streaming of a video.
 *
 * The actions of the file manager one by one, its paths and its uploads are tried on this same host by the CoreBundle
 * tests (FileManagerConfinementTest, FileManagerUploadTest), and the missing folder by the ApiFilesControllerTest of the
 * books.
 */
class VideosSiteTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ENV = 'VIDEOS_BASE_FOLDER';
    private const string VIDEO = '/Trips/Mare & monti #1.mp4';

    private string $root;

    /** The first bytes are the ones of a real MP4: the type of the answer comes from them */
    private string $content;

    /** @var array{server: mixed, env: mixed} */
    private array $previousEnv;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/videos-site-' . bin2hex(random_bytes(4));
        $this->content = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . implode(range(1, 400));
        $fs = new Filesystem();
        $fs->dumpFile($this->root . self::VIDEO, $this->content);
        $fs->dumpFile($this->root . '/Trips/ep 01.MKV', 'mkv');
        $fs->dumpFile($this->root . '/Trips/subs.srt', 'srt');
        $fs->mkdir($this->root . '/Trips/Extra');
        $this->previousEnv = ['server' => $_SERVER[self::ENV] ?? null, 'env' => $_ENV[self::ENV] ?? null];
        $_SERVER[self::ENV] = $_ENV[self::ENV] = $this->root;

        $user = self::role('ROLE_USER', 'User', null);
        $userVideos = self::role('ROLE_USER_VIDEOS', 'User videos', 'VideosBundle', $user);
        $adminVideos = self::role('ROLE_ADMIN_VIDEOS', 'Admin videos', 'VideosBundle', $userVideos);
        $userAnime = self::role('ROLE_USER_ANIME', 'User anime', 'AnimeBundle', $user);
        $adminAnime = self::role('ROLE_ADMIN_ANIME', 'Admin anime', 'AnimeBundle', $userAnime);
        foreach ([$user, $userVideos, $adminVideos, $userAnime, $adminAnime] as $role) {
            $this->roles[$role->getName()] = $role;
        }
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

    private function client(?string $role): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->set(OpenedFileRepository::class, new InMemoryOpenedFileRepository());
        if ($role !== null) {
            $this->logIn($client, $this->createUser([$role]));
        }

        return $client;
    }

    /**
     * @param array<string, string> $server
     *
     * @return string the body, also of a file, which BinaryFileResponse does not give
     */
    private function stream(KernelBrowser $client, array $server = [], string $method = 'GET', string $id = self::VIDEO): string
    {
        $client->request($method, self::url('videos.domain_name', '/api/files/direct'), ['id' => $id], server: $server);

        return $client->getInternalResponse()->getContent();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function videosRoles(): iterable
    {
        yield 'user' => ['ROLE_USER_VIDEOS'];
        yield 'admin' => ['ROLE_ADMIN_VIDEOS'];
    }

    #[DataProvider('videosRoles')]
    public function testTheUsersOfTheSiteOpenItsPagesAndItsApi(string $role): void
    {
        $client = $this->client($role);
        foreach (['/', '/files/Trips', '/videos?id=' . rawurlencode(self::VIDEO), '/api/files/files?id=/', '/api/files/info'] as $path) {
            $client->request('GET', self::url('videos.domain_name', $path));
            self::assertResponseIsSuccessful($path);
        }
    }

    /**
     * @return iterable<string, array{?string, int}> role, answer of the API
     */
    public static function others(): iterable
    {
        yield 'not logged in' => [null, 401];
        yield 'no role of a site' => ['ROLE_USER', 403];
        yield 'the admin of another site' => ['ROLE_ADMIN_ANIME', 403];
    }

    #[DataProvider('others')]
    public function testTheOthersOpenNothing(?string $role, int $apiStatus): void
    {
        $client = $this->client($role);
        foreach (['/', '/files/Trips', '/videos?id=' . rawurlencode(self::VIDEO)] as $page) {
            $client->request('GET', self::url('videos.domain_name', $page));
            self::assertResponseRedirects(message: $page);
            self::assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'), $page);
        }
        foreach (['/files?id=/', '/direct?id=' . rawurlencode(self::VIDEO), '/thumbnail?id=' . rawurlencode(self::VIDEO)] as $route) {
            $client->request('GET', self::url('videos.domain_name', '/api/files' . $route));
            self::assertResponseStatusCodeSame($apiStatus, $route);
            self::assertStringNotContainsString('Trips', (string) $client->getInternalResponse()->getContent(), $route);
        }
    }

    public function testOnlyAnAdminChangesTheVideos(): void
    {
        $rename = ['id' => self::VIDEO, 'name' => 'Mare.mp4'];

        $client = $this->client('ROLE_USER_VIDEOS');
        $client->jsonRequest('POST', self::url('videos.domain_name', '/api/files/rename-file'), $rename);
        self::assertResponseStatusCodeSame(403);
        self::assertFileExists($this->root . self::VIDEO);
        self::ensureKernelShutdown();

        $client = $this->client('ROLE_ADMIN_VIDEOS');
        $client->jsonRequest('POST', self::url('videos.domain_name', '/api/files/rename-file'), $rename);
        self::assertResponseIsSuccessful();
        self::assertSame('/Trips/Mare.mp4', self::jsonResponse($client)['id']);
        self::assertSame($this->content, file_get_contents($this->root . '/Trips/Mare.mp4'));
    }

    public function testTheListingTellsTheVideosFromTheRest(): void
    {
        $client = $this->client('ROLE_USER_VIDEOS');
        $client->request('GET', self::url('videos.domain_name', '/api/files/files'), ['id' => '/Trips']);

        self::assertResponseIsSuccessful();
        $entries = self::jsonResponse($client);
        self::assertSame(
            [['Extra', 'folder'], ['ep 01.MKV', 'video'], ['Mare & monti #1.mp4', 'video'], ['subs.srt', 'file']],
            array_map(static fn (array $entry): array => [$entry['title'], $entry['type']], $entries),
        );
        self::assertSame(self::VIDEO, $entries[2]['id']);
        self::assertSame(strlen($this->content), $entries[2]['size']);
        self::assertSame(filemtime($this->root . self::VIDEO), $entries[2]['date']);
    }

    public function testAVideoIsSentToThePlayer(): void
    {
        $client = $this->client('ROLE_USER_VIDEOS');

        self::assertSame($this->content, $this->stream($client));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'video/mp4');
        self::assertResponseHeaderSame('Accept-Ranges', 'bytes');
        self::assertResponseHeaderSame('Content-Length', (string) strlen($this->content));
        self::assertStringStartsWith('inline', (string) $client->getResponse()->headers->get('Content-Disposition'));

        // What the download of the file manager asks before the file
        self::assertSame('', $this->stream($client, method: 'HEAD'));
        self::assertResponseHeaderSame('Content-Length', (string) strlen($this->content));

        $this->stream($client, id: '/Trips/gone.mp4');
        self::assertResponseStatusCodeSame(409);
    }

    /**
     * @return iterable<string, array{string, int, int}> header, first and last byte of the answer; negative from the end
     */
    public static function ranges(): iterable
    {
        yield 'the first request of a player' => ['bytes=0-', 0, -1];
        yield 'a seek' => ['bytes=500-', 500, -1];
        yield 'a piece' => ['bytes=100-199', 100, 199];
        yield 'the end, where an index can be' => ['bytes=-100', -100, -1];
        yield 'over the end' => ['bytes=1000-5000', 1000, -1];
    }

    #[DataProvider('ranges')]
    public function testAPlayerAsksForAPieceOfTheVideo(string $range, int $first, int $last): void
    {
        $size = strlen($this->content);
        $first = $first < 0 ? $size + $first : $first;
        $last = $last < 0 ? $size + $last : $last;

        $client = $this->client('ROLE_USER_VIDEOS');
        $body = $this->stream($client, ['HTTP_RANGE' => $range]);

        self::assertSame(substr($this->content, $first, $last - $first + 1), $body);
        // The whole file is not a piece of it
        if ($last - $first + 1 < $size) {
            self::assertResponseStatusCodeSame(206);
            self::assertResponseHeaderSame('Content-Range', "bytes $first-$last/$size");
        }
        self::assertResponseHeaderSame('Content-Length', (string) ($last - $first + 1));
    }

    public function testAPieceAfterTheEndIsRefused(): void
    {
        $client = $this->client('ROLE_USER_VIDEOS');
        $this->stream($client, ['HTTP_RANGE' => 'bytes=5000-']);

        self::assertResponseStatusCodeSame(416);
        self::assertResponseHeaderSame('Content-Range', 'bytes */' . strlen($this->content));
    }
}
