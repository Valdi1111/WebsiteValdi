<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\NoteListQuery;
use App\BooksBundle\Repository\BookNoteRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The note lists of a user in a book and in a library, as Doctrine reads them, without a database: their DQL must
 * compile against the mapping (the first once sorted notes by a removed column, and only a real request showed it).
 */
class BookNoteRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheListOfAUserInABookCompiles(): void
    {
        $repository = new BookNoteRepository($this->recordingRegistry(BookNote::class));

        $this->assertSame([], $repository->findByBookAndUser(new Book(), new User()));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('n.book = :book', $dql);
        $this->assertStringContainsString('n.user = :user', $dql);

        $compiled = $this->compileDql($dql);
        $this->assertStringContainsString('FROM book_note', $compiled['sql']);
    }

    public function testTheListOfAUserInALibraryCompiles(): void
    {
        $repository = new BookNoteRepository($this->recordingRegistry(BookNote::class));

        $this->assertSame([], $repository->search(new Library(), new User(), new NoteListQuery(q: '100% sword', color: '#ffeb3b')));
        $this->assertSame([], $repository->search(new Library(), new User(), new NoteListQuery()));
        $this->assertSame([], $repository->findWithBooks([3, 1]));
        $repository->countInLibrary(new Library(), new User());

        [$filtered, $all] = $this->recordedDql;
        $this->assertStringContainsString('((n.text LIKE :term0 OR n.note LIKE :term0)) AND ((n.text LIKE :term1 OR n.note LIKE :term1)) AND n.color = :color', $filtered);
        $this->assertStringEndsWith('WHERE b.library = :library AND n.user = :user', $all);
        $this->assertCount(4, $this->recordedDql);
        foreach ($this->recordedDql as $dql) {
            $this->assertStringContainsString('FROM book_note', $this->compileDql($dql)['sql']);
        }
    }
}
