<?php

namespace App\Tests\MangaBundle\Controller;

use App\CoreBundle\Controller\OpenedFilesTrait;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;

/**
 * The routes of the manga host through the whole stack, without a database: who may call them, and the image of a page.
 * In library 3, part 11 is an archive with two images and a page of HTML, part 12 a folder, part 13 a file that is gone.
 * Library 4 has part 21, and its folder is not there. LibraryRoutesTest covers the parts of another library.
 */
class MangaRoutesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    /** The writes of a reader: their own progress. Any other one is for the admins */
    private const array USER_WRITES = ['manga_api_libraries_id_parts_id_progress', 'manga_api_libraries_id_parts_mark', 'manga_api_libraries_id_series_mark'];
    /** Read by the admins only */
    private const array ADMIN_READS = [
        'manga_api_covers', 'manga_api_libraries_manage', 'manga_api_libraries_folders', 'manga_api_libraries_id_scan_get', 'manga_api_releases_check', 'manga_api_libraries_id_convert_get',
        'manga_api_libraries_id_ignored', 'manga_api_libraries_id_series_id_ignored', 'manga_api_libraries_id_series_id_relink_candidates',
        'manga_api_metadata_search', 'manga_api_libraries_id_metadata_refresh_get', 'manga_api_libraries_id_series_id_covers', 'manga_api_libraries_id_parts_id_covers',
    ];

    private MangaFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg' => MangaFixture::image('one'), '2.jpg' => MangaFixture::image('two', format: 'png'), '3.jpg' => '<html><script>alert(1)</script></html>']);
        $this->fixture->folder('A/Chapter 2', ['1.jpg', '2.jpg']);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    public function testNothingIsOpenWithoutTheRole(): void
    {
        $client = $this->client(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_ADMIN_BOOKS']);

        foreach (self::routes() as $name => $route) {
            $client->jsonRequest($route->getMethods()[0], self::url('manga.domain_name', self::path($route)));

            $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), $name);
        }
    }

    public function testAReaderDoesNotChangeTheLibrary(): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);

        foreach (self::routes() as $name => $route) {
            $method = $route->getMethods()[0];
            // What each user opened is theirs: these routes change no file
            $ownRows = method_exists(OpenedFilesTrait::class, explode('::', $route->getDefault('_controller'))[1] ?? '');
            if ($ownRows || in_array($name, self::USER_WRITES, true) || ($method === 'GET' && !in_array($name, self::ADMIN_READS, true))) {
                continue;
            }
            $client->jsonRequest($method, self::url('manga.domain_name', self::path($route)));

            $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode(), $name);
        }
    }

    /**
     * @return iterable<string, array{int, int, string, string}> part, page, media type, content
     */
    public static function pages(): iterable
    {
        yield 'of an archive' => [11, 1, 'image/jpeg', MangaFixture::image('one')];
        // The type comes from the content, not from the name
        yield 'a PNG called .jpg' => [11, 2, 'image/png', MangaFixture::image('two', format: 'png')];
        yield 'of a folder' => [12, 2, 'image/jpeg', MangaFixture::image('2.jpg')];
    }

    #[DataProvider('pages')]
    public function testTheImageOfAPage(int $part, int $page, string $type, string $content): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);
        $url = self::url('manga.domain_name', "/api/libraries/3/parts/$part/pages/$page");

        $client->request('GET', $url);
        $response = $client->getResponse();

        self::assertResponseIsSuccessful();
        $this->assertSame($content, $client->getInternalResponse()->getContent());
        $this->assertSame([$type, (string) strlen($content), 'nosniff'], [$response->headers->get('Content-Type'), $response->headers->get('Content-Length'), $response->headers->get('X-Content-Type-Options')]);
        $this->assertSame('no-cache, private', $response->headers->get('Cache-Control'));

        $client->request('GET', $url, server: ['HTTP_IF_NONE_MATCH' => $response->getEtag()]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_MODIFIED);
        $this->assertSame('', $client->getInternalResponse()->getContent());
    }

    public function testThePageOfAPhone(): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);
        $this->fixture->archive('A/Chapter 1.zip', ['1.jpg' => MangaFixture::image('one', 1500, 2100), '2.jpg' => MangaFixture::image('two')]);

        $client->request('GET', self::url('manga.domain_name', '/api/libraries/3/parts/11/pages/1?small=1'));
        $content = $client->getInternalResponse()->getContent();
        $response = $client->getResponse();
        $this->assertSame([1200, 1680], array_slice((array) getimagesizefromstring($content), 0, 2));
        $this->assertSame(['image/jpeg', (string) strlen($content)], [$response->headers->get('Content-Type'), $response->headers->get('Content-Length')]);

        $client->request('GET', self::url('manga.domain_name', '/api/libraries/3/parts/11/pages/1'));
        $this->assertNotSame($response->getEtag(), $client->getResponse()->getEtag());

        $client->request('GET', self::url('manga.domain_name', '/api/libraries/3/parts/11/pages/2?small=1'));
        $this->assertSame(MangaFixture::image('two'), $client->getInternalResponse()->getContent(), 'It is not larger');
    }

    public function testThePageOfAKnownVersionStaysInTheBrowser(): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);
        clearstatcache();
        $file = $this->fixture->root . '/A/Chapter 1.zip';
        $version = dechex(filemtime($file)) . '-' . dechex(filesize($file));

        $client->request('GET', self::url('manga.domain_name', "/api/libraries/3/parts/11/pages/1?v=$version"));
        $this->assertSame('immutable, max-age=31536000, private', $client->getResponse()->headers->get('Cache-Control'));

        $client->request('GET', self::url('manga.domain_name', '/api/libraries/3/parts/11/pages/1?v=old'));
        $this->assertSame('no-cache, private', $client->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * @return iterable<string, array{string, int, string}> path, status, message
     */
    public static function refusedPages(): iterable
    {
        yield 'a page of HTML called .jpg' => ['/api/libraries/3/parts/11/pages/3', 422, 'This page is not an image.'];
        yield 'after the last one' => ['/api/libraries/3/parts/11/pages/4', 404, 'Page not found.'];
        yield 'a file that is gone' => ['/api/libraries/3/parts/13/pages/1', 404, 'Chapter 3 is no longer in the library'];
        yield 'a folder that became a link to another place' => ['/api/libraries/3/parts/14/pages/1', 404, 'is no longer in the library'];
    }

    #[DataProvider('refusedPages')]
    public function testAPageThatIsNotServed(string $path, int $status, string $message): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);
        $outside = new MangaFixture();
        $outside->folder('Secret', ['1.jpg']);
        symlink($outside->root . '/Secret', $this->fixture->root . '/A/Link');

        $client->request('GET', self::url('manga.domain_name', $path));
        $outside->cleanup();

        $this->assertSame($status, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString($message, self::jsonResponse($client)['detail']);
        $this->assertStringNotContainsString($this->fixture->root, (string) $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function wrongProgress(): iterable
    {
        yield 'a page before the first' => [['page' => 0]];
        yield 'below the page' => [['page' => 1, 'offset' => 1.5]];
        yield 'above the page' => [['page' => 1, 'offset' => -0.5]];
    }

    /**
     * @param array<string, mixed> $progress
     */
    #[DataProvider('wrongProgress')]
    public function testAProgressThatIsNotSaved(array $progress): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);

        $client->jsonRequest('PUT', self::url('manga.domain_name', '/api/libraries/3/parts/11/progress'), $progress);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string}> method, path, body, message
     */
    public static function wrongBodies(): iterable
    {
        yield 'an unknown kind' => ['PUT', '/parts', ['parts' => [11], 'kind' => 'book'], 'kind'];
        yield 'counted that is not a yes or a no' => ['PUT', '/parts', ['parts' => [11], 'counted' => 'maybe'], 'counted'];
        yield 'no part' => ['PUT', '/parts', ['parts' => [], 'kind' => 'volume'], 'parts'];
        yield 'an unknown reading mode' => ['PUT', '/series', ['series' => [5], 'reading_mode' => 'down'], 'reading_mode'];
        yield 'an unknown direction' => ['PUT', '/series', ['series' => [5], 'reading_direction' => 'down'], 'reading_direction'];
        yield 'an original address without its protocol' => ['PUT', '/series/5', ['title' => 'A', 'reading_mode' => 'auto', 'reading_direction' => 'auto', 'original_url' => 'example.com/title/1'], 'original_url'];
        yield 'an original address that runs a script' => ['PUT', '/series/5', ['title' => 'A', 'reading_mode' => 'auto', 'reading_direction' => 'auto', 'original_url' => 'javascript:alert(1)'], 'original_url'];
        yield 'an unknown setting' => ['PUT', '/settings', ['content' => 'mixed', 'reading_mode' => 'auto', 'reading_direction' => 'auto', 'plain_number' => 'page'], 'plain_number'];
        yield 'an unknown content' => ['PUT', '/settings', ['content' => 'novel', 'reading_mode' => 'auto', 'reading_direction' => 'auto', 'plain_number' => 'auto'], 'content'];
        yield 'a setting that is not there' => ['PUT', '/settings', ['content' => 'mixed', 'reading_mode' => 'auto', 'reading_direction' => 'auto'], 'plain_number'];
        yield 'ids that are not numbers' => ['POST', '/remove', ['series' => ['a'], 'files' => true], 'series'];
        yield 'a path that is not a text' => ['POST', '/restore', ['paths' => [['a']]], 'paths'];
        yield 'nothing to restore' => ['POST', '/restore', [], 'paths'];
        yield 'no target' => ['POST', '/parts/13/relink', [], 'target'];
        yield 'nothing to convert' => ['POST', '/convert', ['parts' => []], 'parts'];
        yield 'no series' => ['PUT', '/series/mark-read', ['series' => []], 'series'];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('wrongBodies')]
    public function testAWrongBodyIsRefused(string $method, string $path, array $body, string $field): void
    {
        $client = $this->client(['ROLE_ADMIN_MANGA']);

        $client->jsonRequest($method, self::url('manga.domain_name', '/api/libraries/3' . $path), $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertStringContainsStringIgnoringCase(str_replace('_', '', $field), str_replace('_', '', self::jsonResponse($client)['detail']));
    }

    public function testAWrongFilterOfTheList(): void
    {
        $client = $this->client(['ROLE_USER_MANGA']);

        $client->request('GET', self::url('manga.domain_name', '/api/libraries/3/series?filter=lost'));

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testTheSettingsOfALibraryAndWhatIsIgnored(): void
    {
        $client = $this->client(['ROLE_ADMIN_MANGA']);
        $this->fixture->file('A/.mangaignore', "/Chapter\\ 2\n");

        $answers = [];
        foreach (['/settings', '/ignored', '/series/5/ignored', '/convert'] as $path) {
            $client->request('GET', self::url('manga.domain_name', "/api/libraries/3$path"));
            self::assertResponseIsSuccessful();
            $answers[] = self::jsonResponse($client);
        }

        $this->assertSame([
            ['content' => 'mixed', 'reading_mode' => 'auto', 'reading_direction' => 'auto', 'plain_number' => 'auto'],
            ['items' => []],
            ['items' => [['path' => 'A/Chapter 2', 'name' => 'Chapter 2', 'rule' => '/Chapter\ 2', 'file' => 'A/.mangaignore']]],
            ['conversion' => null],
        ], $answers);
    }

    public function testALibraryWhoseFolderIsNotThere(): void
    {
        $client = $this->client(['ROLE_ADMIN_MANGA']);

        foreach (['/parts/21/pages/1' => 'GET', '/scan' => 'POST', '/ignored' => 'GET', '/files/files' => 'GET'] as $path => $method) {
            $client->request($method, self::url('manga.domain_name', "/api/libraries/4$path"));

            $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $client->getResponse()->getStatusCode(), $path);
            if ($path !== '/files/files') {
                $this->assertSame('The folder of the library cannot be reached: its disk may not be mounted.', self::jsonResponse($client)['detail']);
            }
        }
    }

    /**
     * @return array<string, Route> the API of the manga, by name
     */
    private static function routes(): array
    {
        $routes = array_filter(
            static::getContainer()->get('router')->getRouteCollection()->all(),
            static fn (Route $route, string $name): bool => str_starts_with($name, 'manga_api_'),
            ARRAY_FILTER_USE_BOTH,
        );
        self::assertGreaterThan(20, count($routes));

        return $routes;
    }

    private static function path(Route $route): string
    {
        return strtr($route->getPath(), [
            '{library}' => '3', '{series}' => '5', '{part}' => '11', '{page}' => '1', '{type}' => 'read', '{name}' => 'a', '{size}' => 'a', '{skin}' => 'a',
        ]);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles): KernelBrowser
    {
        $user = self::role('ROLE_USER_MANGA', 'User manga', 'MangaBundle', self::role('ROLE_USER', 'User', null));
        $this->roles = ['ROLE_USER_MANGA' => $user, 'ROLE_ADMIN_MANGA' => self::role('ROLE_ADMIN_MANGA', 'Admin manga', 'MangaBundle', $user)];
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser($roles));
        // At each request: Doctrine is reset before
        $folder = $this->fixture->root;
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($folder): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $series = new Series($library = MangaFixture::library(3, $folder), 'A');
            $away = MangaFixture::library(4, '/nothing/here');
            foreach ([
                [$library, 3],
                [$away, 4],
                [$series, 5],
                [new Part($series, 'Chapter 1.zip', PartType::Archive)->setNumber(1), 11],
                [new Part($series, 'Chapter 2', PartType::Folder)->setNumber(2), 12],
                [new Part($series, 'Chapter 3.zip', PartType::Archive)->setNumber(3), 13],
                [new Part($series, 'Link', PartType::Folder), 14],
                [new Part(new Series($away, 'B'), 'Chapter 1.zip', PartType::Archive), 21],
            ] as [$entity, $id]) {
                new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
                static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
            }
        }, 1000);

        return $client;
    }
}
