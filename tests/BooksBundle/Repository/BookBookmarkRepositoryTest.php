<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookBookmark;
use App\BooksBundle\Repository\BookBookmarkRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bookmark list of a user in a book, as Doctrine reads it, without a database: its DQL must compile against the
 * mapping (it once sorted notes by a removed column, and only a real request showed it).
 */
class BookBookmarkRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheListOfAUserInABookCompiles(): void
    {
        $repository = new BookBookmarkRepository($this->recordingRegistry(BookBookmark::class));

        $this->assertSame([], $repository->findByBookAndUser(new Book(), new User()));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('b.book = :book', $dql);
        $this->assertStringContainsString('b.user = :user', $dql);

        $compiled = $this->compileDql($dql);
        $this->assertStringContainsString('FROM book_bookmark', $compiled['sql']);
    }
}
