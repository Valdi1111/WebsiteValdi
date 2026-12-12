<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Repository\BookNoteRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The note list of a user in a book, as Doctrine reads it, without a database: its DQL must compile against the
 * mapping (it once sorted notes by a removed column, and only a real request showed it).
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
}
