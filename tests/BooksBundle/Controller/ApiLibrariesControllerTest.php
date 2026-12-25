<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\LibrarySummary;
use App\BooksBundle\Repository\LibraryRepository;
use App\Tests\BooksBundle\Epub\EpubFixture;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The libraries over HTTP, through the whole stack (route, firewall, roles, body, serializer) without a database: what
 * the readers get and what only the books admins do, the folder on the server never sent to a reader, each refusal of
 * LibraryManager with its message, and the library of a book or a shelf for the old addresses.
 *
 * The book and the shelf are put in the identity map of the entity manager, so #[MapEntity] finds them without a query.
 * What LibraryManager saves is covered by LibraryManagerTest.
 */
class ApiLibrariesControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private EpubFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        mkdir($this->fixture->path('Novel'));
        mkdir($this->fixture->path('Comics'));
        $_SERVER['BOOKS_LIBRARY_ROOTS'] = $_ENV['BOOKS_LIBRARY_ROOTS'] = $this->fixture->getDir() . ',relative';
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $admin = self::role('ROLE_ADMIN_BOOKS', 'Books admin', 'Books', $user);
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_ADMIN_BOOKS' => $admin];
    }

    protected function tearDown(): void
    {
        unset($_SERVER['BOOKS_LIBRARY_ROOTS'], $_ENV['BOOKS_LIBRARY_ROOTS']);
        $this->fixture->cleanup();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function request(?string $role, string $method, string $path, ?array $body = null): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $unitOfWork = static::getContainer()->get('doctrine')->getManager()->getUnitOfWork();

        $library = (new Library())->setName('Novels')->setBasePath($this->fixture->path('Novel'));
        $book = (new Book())->setUrl('/Vol 1.epub')->setLibrary($library);
        $orphan = (new Book())->setUrl('/Vol 2.epub');
        $shelf = (new Shelf())->setName('Saga')->setPath('/Saga')->setLibrary($library);
        foreach ([[$library, 3], [$book, 11], [$orphan, 12], [$shelf, 5]] as [$entity, $id]) {
            (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);
            $unitOfWork->registerManaged($entity, ['id' => $id], []);
        }

        $libraries = $this->createStub(LibraryRepository::class);
        // #[MapEntity] asks the repository, which is replaced here
        $libraries->method('find')->willReturnCallback(static fn (mixed $id): ?Library => (int) $id === 3 ? $library : null);
        $libraries->method('findSummaries')->willReturn([
            new LibrarySummary(4, 'Empty', 0, 0, $this->fixture->path('not mounted')),
            new LibrarySummary(3, 'Novels', 846, 31, $this->fixture->path('Novel')),
        ]);
        $libraries->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Library => $criteria === ['name' => 'Taken'] ? new Library() : null);
        static::getContainer()->set(LibraryRepository::class, $libraries);

        if ($role !== null) {
            $this->logIn($client, $this->createUser([$role]));
        }
        $url = self::url('books.domain_name', $path);
        $body === null ? $client->request($method, $url) : $client->jsonRequest($method, $url, $body);

        return $client;
    }

    public function testTheReadersGetTheLibrariesWithoutTheirFolders(): void
    {
        $client = $this->request('ROLE_USER_BOOKS', 'GET', '/api/libraries');

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $this->assertSame([
            ['id' => 4, 'name' => 'Empty', 'books_count' => 0, 'shelves_count' => 0],
            ['id' => 3, 'name' => 'Novels', 'books_count' => 846, 'shelves_count' => 31],
        ], self::jsonResponse($client));
    }

    public function testTheAdminsGetTheFoldersToo(): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', 'GET', '/api/libraries');

        $this->assertSame([$this->fixture->path('not mounted'), $this->fixture->path('Novel')], array_column(self::jsonResponse($client), 'base_path'));
    }

    public function testTheDrawerOfTheAdmins(): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', 'GET', '/api/libraries/manage');

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $this->assertSame([
            'libraries' => [
                ['id' => 4, 'name' => 'Empty', 'books_count' => 0, 'shelves_count' => 0, 'base_path' => $this->fixture->path('not mounted')],
                ['id' => 3, 'name' => 'Novels', 'books_count' => 846, 'shelves_count' => 31, 'base_path' => $this->fixture->path('Novel')],
            ],
            'unavailable' => [4],
            'roots' => [$this->fixture->getDir()],
            'ignored_roots' => ['relative'],
            'folders' => [['path' => $this->fixture->path('Comics'), 'contains_library' => false]],
        ], self::jsonResponse($client));
    }

    public function testTheFoldersInsideAnotherOne(): void
    {
        mkdir($this->fixture->path('Comics/Manga'));
        $client = $this->request('ROLE_ADMIN_BOOKS', 'GET', '/api/libraries/folders?' . http_build_query(['folder' => $this->fixture->path('Comics')]));

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $this->assertSame(['folders' => [['path' => $this->fixture->path('Comics/Manga'), 'contains_library' => false]]], self::jsonResponse($client));

        self::ensureKernelShutdown();
        $client = $this->request('ROLE_ADMIN_BOOKS', 'GET', '/api/libraries/folders?folder=/etc');
        $this->assertSame(Response::HTTP_BAD_REQUEST, $client->getResponse()->getStatusCode());
        $this->assertSame('This folder is not inside one of the allowed folders.', self::jsonResponse($client)['detail']);
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>|null}>
     */
    public static function adminRequests(): iterable
    {
        yield 'the drawer' => ['GET', '/api/libraries/manage', null];
        yield 'the folders' => ['GET', '/api/libraries/folders?folder=/x', null];
        yield 'add' => ['POST', '/api/libraries', ['name' => 'Comics', 'folder' => '/x']];
        yield 'rename' => ['PUT', '/api/libraries/3', ['name' => 'Other']];
        yield 'delete' => ['DELETE', '/api/libraries/3', null];
    }

    /**
     * @param array<string, string>|null $body
     */
    #[DataProvider('adminRequests')]
    public function testOnlyTheAdminsManageTheLibraries(string $method, string $path, ?array $body): void
    {
        $client = $this->request('ROLE_USER_BOOKS', $method, $path, $body);

        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertStringNotContainsString($this->fixture->getDir(), (string) $client->getResponse()->getContent());
    }

    public function testAnonymousUsersGetNothing(): void
    {
        $client = $this->request(null, 'GET', '/api/libraries');

        $this->assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_FOUND, Response::HTTP_UNAUTHORIZED]);
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>, int, string}>
     */
    public static function refusals(): iterable
    {
        yield 'a folder outside the roots' => ['POST', '/api/libraries', ['name' => 'New', 'folder' => '/etc'], Response::HTTP_BAD_REQUEST, 'This folder is not inside one of the allowed folders.'];
        yield 'a missing folder' => ['POST', '/api/libraries', ['name' => 'New', 'folder' => '{dir}/Missing'], Response::HTTP_BAD_REQUEST, 'This folder does not exist on the server.'];
        yield 'the folder of a library' => ['POST', '/api/libraries', ['name' => 'New', 'folder' => '{dir}/Novel'], Response::HTTP_CONFLICT, 'This folder is already the library "Novels".'];
        yield 'a name that is taken' => ['POST', '/api/libraries', ['name' => 'Taken', 'folder' => '{dir}/Comics'], Response::HTTP_CONFLICT, 'Another library already has this name.'];
        yield 'renaming to a name that is taken' => ['PUT', '/api/libraries/3', ['name' => ' Taken '], Response::HTTP_CONFLICT, 'Another library already has this name.'];
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('refusals')]
    public function testEachRefusalComesWithItsMessage(string $method, string $path, array $body, int $status, string $detail): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', $method, $path, str_replace('{dir}', $this->fixture->getDir(), $body));

        $this->assertSame(['title' => Response::$statusTexts[$status], 'status' => $status, 'detail' => $detail], self::jsonResponse($client));
        $this->assertSame($status, $client->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'no name' => ['POST', '/api/libraries', ['name' => '  ', 'folder' => '/x'], 'name: '];
        yield 'no folder' => ['POST', '/api/libraries', ['name' => 'New'], 'folder: '];
        yield 'a name longer than the column' => ['POST', '/api/libraries', ['name' => str_repeat('a', 256), 'folder' => '/x'], 'name: '];
        yield 'renaming to nothing' => ['PUT', '/api/libraries/3', ['name' => ' '], 'name: '];
    }

    /**
     * @param array<string, string> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBody(string $method, string $path, array $body, string $detail): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', $method, $path, $body);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $client->getResponse()->getStatusCode());
        $this->assertStringStartsWith($detail, self::jsonResponse($client)['detail']);
    }

    public function testTheLibraryOfABookAndOfAShelf(): void
    {
        $client = $this->request('ROLE_USER_BOOKS', 'GET', '/api/books/11/library');
        $this->assertSame(['library_id' => 3], self::jsonResponse($client));

        self::ensureKernelShutdown();
        $client = $this->request('ROLE_USER_BOOKS', 'GET', '/api/shelves/5/library');
        $this->assertSame(['library_id' => 3], self::jsonResponse($client));

        self::ensureKernelShutdown();
        $client = $this->request('ROLE_USER_BOOKS', 'GET', '/api/books/12/library');
        $this->assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode());
    }
}
