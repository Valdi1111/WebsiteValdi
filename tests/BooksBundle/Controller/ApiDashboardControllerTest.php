<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\LibraryRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/dashboard over HTTP: the role, and the rows of the user who is logged in. DashboardTest covers what is in them.
 */
class ApiDashboardControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testWithoutTheRole(): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser(['ROLE_USER', 'ROLE_ADMIN', 'ROLE_USER_MANGA']));

        $client->request('GET', self::url('books.domain_name', '/api/dashboard'));

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * User 42 reads book 11, user 43 book 12.
     */
    #[TestWith([42, 11])]
    #[TestWith([43, 12])]
    public function testEachUserGetsTheirOwnRow(int $userId, int $bookId): void
    {
        $this->roles = ['ROLE_USER_BOOKS' => self::role('ROLE_USER_BOOKS', 'Books', 'Books')];
        $client = $this->createClientWithoutDatabase();
        $library = new Library()->setName('Novels');
        new \ReflectionProperty($library, 'id')->setValue($library, 3);
        $books = [];
        foreach ([11, 12] as $id) {
            $book = new Book()->setUrl("/Folder $id/Book.epub")->setLibrary($library)->setBookMetadata(new BookMetadata()->setTitle("Book $id")->setSeries('Saga'));
            new \ReflectionProperty($book, 'id')->setValue($book, $id);
            new \ReflectionProperty($book, 'created')->setValue($book, new \DateTimeImmutable("2026-12-$id 10:00", new \DateTimeZone('UTC')));
            $books[$id] = $book;
        }
        static::getContainer()->set(LibraryRepository::class, $this->createConfiguredStub(LibraryRepository::class, ['findAll' => [$library]]));
        static::getContainer()->set(BookRepository::class, $this->createConfiguredStub(BookRepository::class, ['findRecentlyAdded' => [$books[12], $books[11]], 'findTogether' => $books]));
        $progress = $this->createStub(BookProgressRepository::class);
        $progress->method('findBegun')->willReturnCallback(static function (User $user): array {
            $id = $user->getId() - 31;

            return [['id' => $id, 'url' => "/Folder $id/Book.epub", 'shelf' => null, 'library' => 3, 'fraction' => 0.5, 'lastRead' => new \DateTime('2026-12-27 20:00', new \DateTimeZone('UTC'))]];
        });
        static::getContainer()->set(BookProgressRepository::class, $progress);
        $user = $this->createUser(['ROLE_USER_BOOKS']);
        new \ReflectionProperty($user, 'id')->setValue($user, $userId);
        $this->logIn($client, $user);

        $client->request('GET', self::url('books.domain_name', '/api/dashboard'));

        self::assertResponseIsSuccessful();
        $answer = self::jsonResponse($client);
        $this->assertSame([
            'id' => $bookId, 'library_id' => 3, 'shelf_id' => null, 'title' => "Book $bookId", 'creator' => null, 'series' => 'Saga',
            'cover_url' => null, 'fraction' => 0.5, 'last_read' => '2026-12-27T20:00:00+00:00',
        ], $answer['continue'][0]);
        $this->assertCount(1, $answer['continue']);
        $this->assertSame([[3, 'Novels', [12, 11]]], array_map(static fn (array $row): array => [$row['id'], $row['name'], array_column($row['items'], 'id')], $answer['libraries']));
        $this->assertSame('2026-12-12T10:00:00+00:00', $answer['libraries'][0]['items'][0]['created']);
    }
}
