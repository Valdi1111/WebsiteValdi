<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookProgress;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\BookProgressRepository;
use App\BooksBundle\Repository\BookRepository;
use App\CoreBundle\Entity\User;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries of the home page, and of where to go on in a shelf, compile against the mapping, and read the progress of one
 * user only.
 */
class DashboardQueriesTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheBooksBegun(): void
    {
        $this->assertSame([], new BookProgressRepository($this->recordingRegistry(BookProgress::class))->findBegun(new User()));

        $dql = $this->assertOneQueryCompiles();
        $this->assertStringContainsString('WHERE p.user = :user AND p.fraction > 0 AND b.library IS NOT NULL', $dql, 'A book marked as unread keeps its row, with 0');
        $this->assertStringEndsWith('ORDER BY p.lastRead DESC, b.id DESC', $dql);
    }

    public function testTheBooksBegunOfAShelf(): void
    {
        new BookProgressRepository($this->recordingRegistry(BookProgress::class))->findBegun(new User(), new Shelf());

        $this->assertStringContainsString('p.user = :user AND p.fraction > 0 AND b.library IS NOT NULL AND b.shelf = :shelf', $this->assertOneQueryCompiles());
    }

    public function testTheShelvesLeft(): void
    {
        $this->assertSame([], new BookRepository($this->recordingRegistry(Book::class))->findShelvesLeft(new User()));

        $this->assertStringContainsString('LEFT JOIN b.bookProgresses bp WITH bp.user = :user', $this->assertOneQueryCompiles(), 'A book that only others finished is left');
    }

    public function testTheBooks(): void
    {
        $repository = new BookRepository($this->recordingRegistry(Book::class));

        $this->assertSame([], $repository->findTogether([1], [2, 3], []));
        $dql = $this->assertOneQueryCompiles();
        $this->assertStringStartsWith('SELECT b, bm, s', $dql, 'The metadata and the shelf are not loaded book by book');
        $this->assertStringEndsWith('ORDER BY b.url ASC', $dql, 'As NextBookFinder gets them');

        $this->assertSame([], $repository->findRecentlyAdded(new Library(), 20));
        $dql = $this->assertOneQueryCompiles();
        $this->assertStringStartsWith('SELECT b, bm', $dql);
        $this->assertStringEndsWith('WHERE b.library = :library ORDER BY b.created DESC, b.id DESC', $dql);
    }

    private function assertOneQueryCompiles(): string
    {
        $this->assertCount(1, $this->recordedDql);
        $dql = array_pop($this->recordedDql);
        ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($dql);
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertSame([], $deprecations, $dql);

        return $dql;
    }
}
