<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\RelinkException;
use App\BooksBundle\Service\Relink\BookRelinker;
use App\BooksBundle\Service\Relink\ShelfRelinker;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Relink" as the browser asks for it, through the whole stack without a database: only the admins of the books, what the
 * body becomes, and the reason of a refusal. What it does is in BookRelinkerTest and ShelfRelinkerTest.
 */
class ApiRelinkControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string BOOK = '/api/libraries/3/books/11/relink';
    private const string SHELF = '/api/libraries/3/shelves/5/relink';

    /** @var list<array{?int, int|string}> the ids and the targets that the services got */
    private array $relinked = [];

    protected function setUp(): void
    {
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_ADMIN_BOOKS' => self::role('ROLE_ADMIN_BOOKS', 'Books admin', 'Books', $user)];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(string $method, string $path, array $body = [], string $role = 'ROLE_ADMIN_BOOKS'): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $library = new Library()->setName('Novels');
        $entities = [[$library, 3], [new Book()->setUrl('/Saga/Vol 1.epub')->setLibrary($library), 11], [new Shelf()->setName('Saga')->setPath('/Saga')->setLibrary($library), 5]];
        foreach ($entities as [$entity, $id]) {
            new \ReflectionProperty($entity, 'id')->setValue($entity, $id);
            static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($entity, ['id' => $id], []);
        }
        foreach ([BookRelinker::class, ShelfRelinker::class] as $class) {
            $relinker = $this->createStub($class);
            $relinker->method('candidates')->willReturnCallback(static fn (Book|Shelf $gone): array => [['id' => $gone instanceof Book ? 12 : '/New']]);
            $relinker->method('relink')->willReturnCallback(function (Book|Shelf $gone, int|string $target): void {
                if ($target === '/Taken') {
                    throw RelinkException::conflict('The reason.');
                }
                $this->relinked[] = [$gone->getId(), $target];
            });
            static::getContainer()->set($class, $relinker);
        }

        $this->logIn($client, $this->createUser([$role]));
        $client->jsonRequest($method, self::url('books.domain_name', $path), $body);

        return $client;
    }

    #[TestWith([self::BOOK, 12])]
    #[TestWith([self::SHELF, '/New'])]
    public function testTheCandidates(string $path, int|string $id): void
    {
        $client = $this->request('GET', $path);

        self::assertResponseIsSuccessful();
        $this->assertSame(['candidates' => [['id' => $id]]], self::jsonResponse($client));
    }

    #[TestWith([self::BOOK, 12, 11])]
    #[TestWith([self::BOOK, '/New/Vol 1.epub', 11])]
    #[TestWith([self::SHELF, '/New', 5])]
    public function testRelink(string $path, int|string $target, int $id): void
    {
        $client = $this->request('POST', $path, ['target' => $target]);

        self::assertResponseIsSuccessful();
        $this->assertSame(['id' => $id], self::jsonResponse($client));
        $this->assertSame([[$id, $target]], $this->relinked, 'An id stays a number, a path a text');
    }

    public function testTheReasonOfARefusal(): void
    {
        $client = $this->request('POST', self::BOOK, ['target' => '/Taken']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertSame('The reason.', self::jsonResponse($client)['detail']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'nothing chosen' => [[]];
        yield 'null' => [['target' => null]];
        yield 'a list' => [['target' => [12]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBody(array $body): void
    {
        $this->request('POST', self::BOOK, $body);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame([], $this->relinked);
    }

    public function testOnlyTheAdmins(): void
    {
        foreach ([['GET', self::BOOK], ['POST', self::BOOK], ['GET', self::SHELF], ['POST', self::SHELF]] as [$method, $path]) {
            self::ensureKernelShutdown();
            $this->request($method, $path, ['target' => '/New'], 'ROLE_USER_BOOKS');

            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
        $this->assertSame([], $this->relinked);
    }
}
