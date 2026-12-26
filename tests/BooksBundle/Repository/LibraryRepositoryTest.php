<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\LibraryRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries on the libraries, compiled against the mapping without a database: the list and its counts are one query,
 * whatever the number of libraries, and the counts before a deletion read the books and the shelves of that library.
 */
class LibraryRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testTheListIsOneQuery(): void
    {
        $this->assertSame([], new LibraryRepository($this->recordingRegistry(Library::class))->findSummaries());

        $this->assertCount(1, $this->recordedDql);
        ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($this->recordedDql[0]);
        $this->assertSame([], $deprecations);
        $this->assertMatchesRegularExpression('/\(SELECT COUNT\((\w+)\.id\) AS \w+ FROM book \1 WHERE \1\.library_id = \w+\.id\)/', $sql);
        $this->assertMatchesRegularExpression('/\(SELECT COUNT\((\w+)\.id\) AS \w+ FROM book_shelf \1 WHERE \1\.library_id = \w+\.id\)/', $sql);
        $this->assertMatchesRegularExpression('/ORDER BY \w+\.name ASC, \w+\.id ASC$/', $sql);
    }

    public function testTheCountsBeforeADeletion(): void
    {
        $this->assertSame([0, 0], new LibraryRepository($this->recordingRegistry(Library::class))->countContent(new Library()));

        $this->assertCount(2, $this->recordedDql);
        foreach (['book', 'book_shelf'] as $i => $table) {
            ['sql' => $sql, 'deprecations' => $deprecations] = $this->compileDql($this->recordedDql[$i]);
            $this->assertSame([], $deprecations);
            $this->assertMatchesRegularExpression("/^SELECT COUNT\(\w+\.id\) AS \w+ FROM $table \w+ WHERE \w+\.library_id = \?$/", $sql);
        }
    }
}
