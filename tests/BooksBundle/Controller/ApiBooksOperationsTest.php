<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Service\BookAdder;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\MetadataRefresher;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Add books" and "Refresh metadata" as the browser asks for them, through the whole stack without a database: only the
 * admins of the books, what the bodies become, and what is refused at once. What the worker does is in BookAdderTest and
 * MetadataRefresherTest.
 */
class ApiBooksOperationsTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string ADD = '/api/libraries/3/books';
    private const string REFRESH = '/api/libraries/3/metadata/refresh';

    /** @var list<array<mixed>> what the two services were asked for */
    private array $started = [];

    protected function setUp(): void
    {
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_ADMIN_BOOKS' => self::role('ROLE_ADMIN_BOOKS', 'Books admin', 'Books', $user)];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, array $body, string $role = 'ROLE_ADMIN_BOOKS', string $folder = __DIR__): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $library = new Library()->setName('Novels')->setBasePath($folder);
        new \ReflectionProperty(Library::class, 'id')->setValue($library, 3);
        static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($library, ['id' => 3], []);

        $adder = $this->createStub(BookAdder::class);
        $adder->method('start')->willReturnCallback(function (Library $library, array $files, User $user): array {
            if ($files === ['/../a.epub']) {
                throw new InvalidBookPathException('Invalid book path: directory traversal is forbidden.');
            }
            $this->started[] = [$library->getId(), $files, $user->getId()];

            return ['status' => 'queued', 'total' => count($files)];
        });
        static::getContainer()->set(BookAdder::class, $adder);
        $refresher = $this->createStub(MetadataRefresher::class);
        $refresher->method('start')->willReturnCallback(function (Library $library, ?array $books, ?string $shelf): array {
            $this->started[] = [$library->getId(), $books, $shelf];

            return ['status' => 'queued'];
        });
        static::getContainer()->set(MetadataRefresher::class, $refresher);
        $shelfRefresher = $this->createStub(ShelfMetadataRefresher::class);
        $shelfRefresher->method('start')->willReturnCallback(function (Library $library, ?int $shelf, bool $replaceLocked): void {
            $this->started[] = ['shelves', $library->getId(), $shelf, $replaceLocked];
        });
        static::getContainer()->set(ShelfMetadataRefresher::class, $shelfRefresher);

        $this->logIn($client, $this->createUser([$role]));
        $client->jsonRequest('POST', self::url('books.domain_name', $path), $body);

        return $client;
    }

    public function testTheChosenFilesAreQueued(): void
    {
        // One that is longer than the column is refused by the worker: here it would stop the others
        $files = ['/Saga/Vol 1.epub', '/Vol 2.EPUB', '/' . str_repeat('a', 255) . '.epub'];
        $client = $this->post(self::ADD, ['files' => $files]);

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $this->assertSame(['status' => 'queued', 'total' => 3], self::jsonResponse($client));
        $this->assertSame([[3, $files, 42]], $this->started, 'With the user who asks');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array<mixed>>}>
     */
    public static function refreshes(): iterable
    {
        yield 'the whole library' => [[], [[3, null, null], ['shelves', 3, null, false]]];
        yield 'some books' => [['books' => [7, 8]], [[3, [7, 8], null]]];
        yield 'a shelf' => [['shelf' => '5', 'replace_locked' => true], [[3, null, '5'], ['shelves', 3, 5, true]]];
        yield 'the books in no shelf' => [['shelf' => 'none'], [[3, null, 'none']]];
    }

    /**
     * @param array<string, mixed> $body
     * @param list<array<mixed>>   $started the books, then the shelves
     */
    #[DataProvider('refreshes')]
    public function testARefreshIsQueued(array $body, array $started): void
    {
        $client = $this->post(self::REFRESH, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_ACCEPTED);
        $this->assertSame(['status' => 'queued'], self::jsonResponse($client));
        $this->assertSame($started, $this->started);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'no file' => [self::ADD, ['files' => []]];
        yield 'too many files' => [self::ADD, ['files' => array_fill(0, 5001, '/a.epub')]];
        yield 'an empty path' => [self::ADD, ['files' => ['/a.epub', '']]];
        yield 'another extension' => [self::ADD, ['files' => ['/a.pdf']]];
        yield 'epub in the middle' => [self::ADD, ['files' => ['/a.epub.exe']]];
        // "$" would also match before a final line break
        yield 'epub followed by a line break' => [self::ADD, ['files' => ["/a.epub\n"]]];
        yield 'a book that is not an id' => [self::REFRESH, ['books' => ['a']]];
        yield 'an unknown shelf' => [self::REFRESH, ['shelf' => 'all']];
        yield 'an empty shelf, which is not the whole library' => [self::REFRESH, ['shelf' => '']];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBody(string $path, array $body): void
    {
        $this->post($path, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame([], $this->started);
    }

    public function testAPathThatCouldLeaveTheLibrary(): void
    {
        $client = $this->post(self::ADD, ['files' => ['/../a.epub']]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame('Invalid book path: directory traversal is forbidden.', self::jsonResponse($client)['detail']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function operations(): iterable
    {
        yield 'add' => [self::ADD, ['files' => ['/a.epub']]];
        yield 'refresh' => [self::REFRESH, []];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('operations')]
    public function testALibraryWithoutItsFolder(string $path, array $body): void
    {
        $client = $this->post($path, $body, folder: __DIR__ . '/not mounted');

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $this->assertStringContainsString('may not be mounted', self::jsonResponse($client)['detail']);
        $this->assertSame([], $this->started);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('operations')]
    public function testOnlyTheAdmins(string $path, array $body): void
    {
        $this->post($path, $body, 'ROLE_USER_BOOKS');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame([], $this->started);
    }
}
