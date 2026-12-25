<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\Tests\BooksBundle\Epub\EpubFixture;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/libraries/{library}/shelves/preview as the browser sends it, through the whole stack (route, firewall,
 * roles, query string, serializer) without a database: only the Books admins get it, the JSON, each error with its
 * message in `detail`, 422 without a path as for the creation.
 *
 * The library is put in the identity map of the entity manager, so #[MapEntity] finds it without a query; the two
 * repositories the preview reads are replaced.
 */
class ApiShelvesPreviewTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private EpubFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('Overlord/Vol 1.epub', 'book');
        $this->fixture->createFile('Overlord/New.epub', 'book');
        $this->fixture->createFile('Saga/Vol 1.epub', 'book');
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $admin = self::role('ROLE_ADMIN_BOOKS', 'Books admin', 'Books', $user);
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_ADMIN_BOOKS' => $admin];
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    /**
     * @param array<string, string> $query
     */
    private function request(?string $role, array $query): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();

        $library = (new Library())->setName('Test library')->setBasePath($this->fixture->getDir());
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($library, ['id' => 3], []);

        $shelf = (new Shelf())->setName('Saga')->setPath('/Saga')->setLibrary($library);
        (new \ReflectionProperty(Shelf::class, 'id'))->setValue($shelf, 5);
        $shelves = $this->createStub(ShelfRepository::class);
        $shelves->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Shelf => in_array($criteria, [['library' => $library, 'path' => '/Saga'], ['library' => $library, 'name' => 'Saga']], true) ? $shelf : null);
        static::getContainer()->set(ShelfRepository::class, $shelves);

        $book = (new Book())->setUrl('/Overlord/Vol 1.epub')->setLibrary($library)->setShelf($shelf);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 11);
        $book->setBookMetadata((new BookMetadata())->setTitle('Overlord 1'));
        $books = $this->createStub(BookRepository::class);
        $books->method('getWithPath')->willReturnCallback(static fn (Library $of, string $path): array => $of === $library && $path === '/Overlord' ? [$book] : []);
        static::getContainer()->set(BookRepository::class, $books);

        if ($role !== null) {
            $this->logIn($client, $this->createUser([$role]));
        }
        $client->request('GET', self::url('books.domain_name', '/api/libraries/3/shelves/preview?' . http_build_query($query)));

        return $client;
    }

    public function testTheAnswer(): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', ['path' => '/Overlord']);

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $this->assertSame([
            'path' => '/Overlord',
            'name' => 'Overlord',
            'name_available' => true,
            'books' => [
                ['id' => 11, 'title' => 'Overlord 1', 'url' => '/Overlord/Vol 1.epub', 'cover_url' => null, 'shelf' => ['id' => 5, 'name' => 'Saga']],
            ],
            'unregistered_count' => 1,
        ], self::jsonResponse($client));
    }

    public function testOnlyTheAdminsOfTheBooksGetIt(): void
    {
        $client = $this->request('ROLE_USER_BOOKS', ['path' => '/Overlord']);

        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertStringNotContainsString('Vol 1', (string) $client->getResponse()->getContent());
    }

    public function testAnonymousUsersDoNotGetIt(): void
    {
        $client = $this->request(null, ['path' => '/Overlord']);

        $this->assertContains($client->getResponse()->getStatusCode(), [Response::HTTP_FOUND, Response::HTTP_UNAUTHORIZED]);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function errors(): iterable
    {
        yield 'a path that leaves the library' => ['/../x', Response::HTTP_BAD_REQUEST, 'Invalid shelf path.'];
        yield 'a deeper folder' => ['/Overlord/Part 2', Response::HTTP_BAD_REQUEST, 'A shelf must be a folder at the root of the library.'];
        yield 'a missing folder' => ['/Missing', Response::HTTP_NOT_FOUND, 'This folder does not exist in the library.'];
        yield 'a folder with a shelf' => ['/Saga', Response::HTTP_CONFLICT, 'This folder already has a shelf.'];
    }

    #[DataProvider('errors')]
    public function testEachErrorComesWithItsMessage(string $path, int $status, string $detail): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', ['path' => $path]);

        $this->assertSame($status, $client->getResponse()->getStatusCode());
        $this->assertSame(['title' => Response::$statusTexts[$status], 'status' => $status, 'detail' => $detail], self::jsonResponse($client));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'no path' => [[]];
        yield 'an empty path' => [['path' => '']];
        yield 'a path longer than the column' => [['path' => '/' . str_repeat('a', 255)]];
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('invalidQueries')]
    public function testAnInvalidQueryIsRefusedAsTheBodyOfTheCreation(array $query): void
    {
        $client = $this->request('ROLE_ADMIN_BOOKS', $query);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $client->getResponse()->getStatusCode());
        $this->assertStringStartsWith('path: ', self::jsonResponse($client)['detail']);
    }
}
