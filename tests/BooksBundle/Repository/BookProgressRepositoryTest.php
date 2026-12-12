<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Repository\BookProgressRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The progress lookup as Doctrine reads it, without a database. It used to sort by fields BookProgress does not
 * have (sectionIndex, id), so its DQL did not even parse.
 */
class BookProgressRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheProgressOfAUserInABookCompiles(): void
    {
        $book = new Book();
        $user = new User();
        $repository = new BookProgressRepository($this->recordingRegistry(BookProgress::class));

        $this->assertNull($repository->findByBookAndUser($book, $user));

        $this->assertCount(1, $this->recordedDql);
        $dql = $this->recordedDql[0];
        $this->assertStringContainsString('p.book = :book AND p.user = :user', $dql);
        $this->assertStringNotContainsString('ORDER BY', $dql);

        $compiled = $this->compileDql($dql);
        $this->assertStringContainsString('FROM book_progress', $compiled['sql']);
    }
}
