<?php

namespace App\Tests\MangaBundle\Controller;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\LibrarySummary;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Service\LibraryManager;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The libraries over HTTP, without a database: the folder on the server never sent to a reader, MANGA_LIBRARY_ROOTS, each
 * refusal of LibraryManager with its message, the scan of a new library, and the library of a series or a part.
 * MangaRoutesTest covers the roles, LibraryManagerTest the deletion.
 */
class ApiLibrariesControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private MangaFixture $fixture;
    private string $previousRoots;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->fixture->folder('Manga/A', ['1.jpg']);
        $this->fixture->folder('Manhwa/B', ['1.jpg']);
        // Read by the services of the tests that follow too
        $this->previousRoots = $_SERVER['MANGA_LIBRARY_ROOTS'];
        self::setRoots($this->fixture->root . ',relative');
        $user = self::role('ROLE_USER_MANGA', 'User manga', 'MangaBundle');
        $this->roles = ['ROLE_USER_MANGA' => $user, 'ROLE_ADMIN_MANGA' => self::role('ROLE_ADMIN_MANGA', 'Admin manga', 'MangaBundle', $user)];
    }

    protected function tearDown(): void
    {
        self::setRoots($this->previousRoots);
        $this->fixture->cleanup();
        parent::tearDown();
    }

    public function testTheLibraries(): void
    {
        $libraries = [['id' => 4, 'name' => 'Away', 'series_count' => 0], ['id' => 3, 'name' => 'Manga', 'series_count' => 12]];

        $this->assertSame($libraries, $this->json('ROLE_USER_MANGA', 'GET', '/api/libraries'), 'Without their folders');

        $folders = array_column($this->json('ROLE_ADMIN_MANGA', 'GET', '/api/libraries'), 'base_path');
        $this->assertSame(['/not/mounted', $this->fixture->root . '/Manga'], $folders);
    }

    public function testTheDrawerOfTheAdmins(): void
    {
        $root = $this->fixture->root;

        $this->assertSame([
            'libraries' => [
                ['id' => 4, 'name' => 'Away', 'series_count' => 0, 'base_path' => '/not/mounted'],
                ['id' => 3, 'name' => 'Manga', 'series_count' => 12, 'base_path' => "$root/Manga"],
            ],
            'unavailable' => [4],
            'roots' => [$root],
            'ignored_roots' => ['relative'],
            'folders' => [['path' => "$root/Manhwa", 'contains_library' => false]],
        ], $this->json('ROLE_ADMIN_MANGA', 'GET', '/api/libraries/manage'));
        $this->assertSame(
            ['folders' => [['path' => "$root/Manhwa/B", 'contains_library' => false]]],
            $this->json('ROLE_ADMIN_MANGA', 'GET', '/api/libraries/folders?' . http_build_query(['folder' => "$root/Manhwa"])),
        );
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>|null, int, string}>
     */
    public static function refusals(): iterable
    {
        yield 'the folders outside the roots' => ['GET', '/api/libraries/folders?folder=/etc', null, 400, 'This folder is not inside one of the allowed folders.'];
        yield 'a missing folder' => ['POST', '/api/libraries', ['name' => 'New', 'folder' => '{root}/Missing'], 400, 'This folder does not exist on the server.'];
        yield 'the folder of a library' => ['POST', '/api/libraries', ['name' => 'New', 'folder' => '{root}/Manga'], 409, 'This folder is already the library "Manga".'];
        yield 'a name that is taken' => ['POST', '/api/libraries', ['name' => 'Taken', 'folder' => '{root}/Manhwa'], 409, 'Another library already has this name.'];
        yield 'no name' => ['POST', '/api/libraries', ['name' => ' ', 'folder' => '{root}/Manhwa'], 422, 'name: This value should not be blank.'];
        yield 'renaming to a name that is taken' => ['PUT', '/api/libraries/3', ['name' => ' Taken '], 409, 'Another library already has this name.'];
        yield 'a library that does not exist' => ['DELETE', '/api/libraries/9', null, 404, 'Library not found.'];
    }

    /**
     * @param array<string, string>|null $body
     */
    #[DataProvider('refusals')]
    public function testEachRefusalComesWithItsMessage(string $method, string $path, ?array $body, int $status, string $detail): void
    {
        $body = $body === null ? null : str_replace('{root}', $this->fixture->root, $body);

        $this->assertStringContainsString($detail, $this->json('ROLE_ADMIN_MANGA', $method, $path, $body, $status)['detail']);
        $this->assertSame([], static::getContainer()->get('messenger.transport.core_async')->getSent());
    }

    public function testWithoutRootsNoLibraryIsAdded(): void
    {
        self::setRoots('');

        $error = $this->json('ROLE_ADMIN_MANGA', 'POST', '/api/libraries', ['name' => 'New', 'folder' => '/x'], Response::HTTP_BAD_REQUEST);

        $this->assertSame('No library can be added: MANGA_LIBRARY_ROOTS lists no folder.', $error['detail']);
    }

    public function testANewLibraryIsScanned(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $manager = $this->createStub(LibraryManager::class);
        $manager->method('create')->willReturnCallback(static fn (string $name, string $folder): Library => MangaFixture::library(7, $folder, $name));
        static::getContainer()->set(LibraryManager::class, $manager);
        static::getContainer()->set(ScanProgress::class, new ScanProgress(new ArrayAdapter()));

        $client->jsonRequest('POST', self::url('manga.domain_name', '/api/libraries'), ['name' => 'New', 'folder' => $this->fixture->root . '/Manhwa']);

        self::assertResponseIsSuccessful();
        $this->assertSame(['id' => 7], self::jsonResponse($client));
        $queued = static::getContainer()->get('messenger.transport.core_async')->getSent();
        $this->assertCount(1, $queued);
        $this->assertEquals(new RunCommandMessage('manga:scan --library=7', throwOnFailure: false), $queued[0]->getMessage());
    }

    public function testADeletedLibraryIsAnsweredWithItsId(): void
    {
        $client = $this->client('ROLE_ADMIN_MANGA');
        $manager = $this->createStub(LibraryManager::class);
        // As Doctrine does
        $manager->method('delete')->willReturnCallback(static fn (Library $library) => new \ReflectionProperty($library, 'id')->setValue($library, null));
        static::getContainer()->set(LibraryManager::class, $manager);

        $client->request('DELETE', self::url('manga.domain_name', '/api/libraries/3'));

        self::assertResponseIsSuccessful();
        $this->assertSame(['id' => 3], self::jsonResponse($client));
    }

    public function testTheLibraryOfASeriesAndOfAPart(): void
    {
        foreach (['/api/series/5/library', '/api/parts/11/library'] as $path) {
            $this->assertSame(['library_id' => 3], $this->json('ROLE_USER_MANGA', 'GET', $path));
        }
        foreach (['/api/series/6/library', '/api/parts/12/library'] as $path) {
            $this->assertSame('It is in no library.', $this->json('ROLE_USER_MANGA', 'GET', $path, status: Response::HTTP_NOT_FOUND)['detail']);
        }
    }

    private static function setRoots(string $roots): void
    {
        $_SERVER['MANGA_LIBRARY_ROOTS'] = $_ENV['MANGA_LIBRARY_ROOTS'] = $roots;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function json(string $role, string $method, string $path, ?array $body = null, int $status = Response::HTTP_OK): array
    {
        $client = $this->client($role);
        $url = self::url('manga.domain_name', $path);
        $body === null ? $client->request($method, $url) : $client->jsonRequest($method, $url, $body);
        self::assertResponseStatusCodeSame($status);

        return self::jsonResponse($client);
    }

    /**
     * Series 5 and part 11 are in library 3, series 6 and part 12 in none.
     */
    private function client(string $role): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = $this->createClientWithoutDatabase();
        $library = MangaFixture::library(3, $this->fixture->root . '/Manga');
        $series = new Series($library, 'A');
        $before = new Series($library, 'B');
        new \ReflectionProperty($before, 'library')->setValue($before, null);
        foreach ([
            [$library, 3],
            [$series, 5],
            [$before, 6],
            [new Part($series, 'Chapter 1.zip', PartType::Archive), 11],
            [new Part($before, 'Chapter 1.zip', PartType::Archive), 12],
        ] as [$entity, $id]) {
            new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
            static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
        }

        $libraries = $this->createStub(LibraryRepository::class);
        // #[MapEntity] asks the repository, which is replaced here
        $libraries->method('find')->willReturnCallback(static fn (mixed $id): ?Library => (int) $id === 3 ? $library : null);
        $libraries->method('findSummaries')->willReturn([
            new LibrarySummary(4, 'Away', 0, '/not/mounted'),
            new LibrarySummary(3, 'Manga', 12, $this->fixture->root . '/Manga'),
        ]);
        $libraries->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Library => $criteria === ['name' => 'Taken'] ? MangaFixture::library(4, name: 'Taken') : null);
        static::getContainer()->set(LibraryRepository::class, $libraries);
        $this->logIn($client, $this->createUser([$role]));

        return $client;
    }
}
