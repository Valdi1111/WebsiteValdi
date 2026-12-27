<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\NoteListQuery;
use App\BooksBundle\Repository\BookNoteRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/libraries/{library}/notes and …/notes/export as the browser sends them, through the whole stack without a
 * database: the JSON of a page, the Markdown file, the search and the colour given to the repository with the user who
 * asks, 400 for the values it refuses, nothing without the role of the Books.
 */
class ApiNotesControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    /** @var list<array{Library, User, NoteListQuery}> */
    private array $searches = [];

    private function request(string $role, string $path): KernelBrowser
    {
        $user = self::role('ROLE_USER_BOOKS', 'Books', 'Books');
        $this->roles = ['ROLE_USER_BOOKS' => $user, 'ROLE_USER_ANIME' => self::role('ROLE_USER_ANIME', 'Anime', 'Anime')];
        $client = $this->createClientWithoutDatabase();

        $library = (new Library())->setName('Test library');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($library, 3);
        static::getContainer()->get('doctrine')->getManager()->getUnitOfWork()->registerManaged($library, ['id' => 3], []);

        $book = (new Book())->setUrl('/Overlord/Vol 1.epub')->setLibrary($library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 11);
        $book->setBookMetadata((new BookMetadata())->setTitle('Overlord 1')->setCreator('Kugane Maruyama'));
        $note = (new BookNote())->setBook($book)->setCfi('epubcfi(/6/8!/4/2,/1:0,/1:12)')->setText('A quote')->setNote('My comment')->setChapter('Prologue');
        (new \ReflectionProperty(BookNote::class, 'id'))->setValue($note, 41);

        $notes = $this->createStub(BookNoteRepository::class);
        $notes->method('search')->willReturnCallback(function (Library $library, User $user, NoteListQuery $query) use ($note): array {
            $this->searches[] = [$library, $user, $query];

            return [['id' => 41, 'bookId' => 11, 'cfi' => $note->getCfi()]];
        });
        $notes->method('findWithBooks')->willReturn([41 => $note]);
        $notes->method('countInLibrary')->willReturn(7);
        static::getContainer()->set(BookNoteRepository::class, $notes);

        $this->logIn($client, $this->createUser([$role]));
        $client->request('GET', self::url('books.domain_name', '/api/libraries/3/notes' . $path));

        return $client;
    }

    public function testAPage(): void
    {
        $client = $this->request('ROLE_USER_BOOKS', '?q=quote&color=%23ffeb3b&limit=10');

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $this->assertSame([
            'groups' => [[
                'book' => ['id' => 11, 'title' => 'Overlord 1', 'creator' => 'Kugane Maruyama', 'cover_url' => null],
                'notes' => [[
                    'id' => 41, 'cfi' => 'epubcfi(/6/8!/4/2,/1:0,/1:12)', 'text' => 'A quote', 'note' => 'My comment', 'color' => '#ffeb3b',
                    'chapter' => 'Prologue', 'created' => null, 'prefix' => null, 'suffix' => null, 'section_href' => null,
                ]],
            ]],
            'notes_count' => 1,
            'total_count' => 7,
        ], self::jsonResponse($client));
        [[$library, $user, $query]] = $this->searches;
        $this->assertSame(3, $library->getId());
        $this->assertSame(42, $user->getId(), 'The user who asks');
        $this->assertEquals(new NoteListQuery(limit: 10, q: 'quote', color: '#ffeb3b'), $query);
    }

    public function testTheMarkdownFile(): void
    {
        $response = $this->request('ROLE_USER_BOOKS', '/export?q=quote')->getResponse();

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('text/markdown; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=Notes.md', $response->headers->get('Content-Disposition'));
        $this->assertSame("# Overlord 1\n\nKugane Maruyama\n\n**Prologue**\n\n> A quote\n\nMy comment\n", $response->getContent());
        $this->assertSame('quote', $this->searches[0][2]->q);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'a page too large' => ['limit=101'];
        yield 'a negative offset' => ['offset=-1'];
        yield 'not a colour' => ['color=red'];
        yield 'a search too long' => ['q=' . str_repeat('a', 256)];
    }

    #[DataProvider('invalidQueries')]
    public function testAValueThatIsRefused(string $query): void
    {
        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->request('ROLE_USER_BOOKS', "?$query")->getResponse()->getStatusCode());
        $this->assertSame([], $this->searches);
    }

    public function testOnlyTheUsersOfTheBooks(): void
    {
        $this->assertSame(Response::HTTP_FORBIDDEN, $this->request('ROLE_USER_ANIME', '')->getResponse()->getStatusCode());
    }
}
