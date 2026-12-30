<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\FileChecker;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * "Check files" on a temporary library: which books and shelves become missing or are found again, and what is written.
 */
class FileCheckerTest extends TestCase
{
    private EpubFixture $fixture;
    private Library $library;

    /** @var list<array{list<int>, bool}> the books written, and what they are now */
    private array $written = [];

    private int $flushes = 0;

    /** How many times the open pages were told */
    private int $told = 0;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->fixture->createFile('library/Saga/Vol 1.epub', 'one');
        $this->fixture->createFile('library/Saga/Vol 2.epub', 'two');
        mkdir($this->fixture->path('unmounted'));
        $this->library = new Library()->setName('Novels')->setBasePath($this->fixture->path('library'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testOnlyWhatChangedIsWritten(): void
    {
        $saga = $this->shelf('/Saga', true);
        $gone = $this->shelf('/Gone', false);
        $before = $this->shelf('/Gone before', true);

        $missing = $this->check([
            [1, '/Saga/Vol 1.epub', false],
            [2, '/Saga/Vol 2.epub', true],
            [3, '/Gone/Vol 1.epub', false],
            [4, '/Gone before/Vol 1.epub', true],
            [5, '/Saga/Vol 3.epub', false],
        ]);

        $this->assertSame([3, 4, 5], $missing, 'Also the ones that were missing before');
        $this->assertSame([[[3, 5], true], [[2], false]], $this->written);
        $this->assertSame([false, true, true], [$saga->isMissing(), $gone->isMissing(), $before->isMissing()]);
        $this->assertSame([1, 1], [$this->flushes, $this->told], 'One update for the pages, whatever the number of books');
    }

    public function testNothingChanged(): void
    {
        $this->shelf('/Saga', false);
        $this->shelf('/Gone', true);

        $this->assertSame([3], $this->check([[1, '/Saga/Vol 1.epub', false], [3, '/Gone/Vol 1.epub', true]]));

        $this->assertSame([[], 0, 0], [$this->written, $this->flushes, $this->told]);
    }

    public function testAShelfWithoutBooksWhoseFolderIsGone(): void
    {
        $shelf = $this->shelf('/Gone', false);

        $this->assertSame([], $this->check([]));

        $this->assertTrue($shelf->isMissing());
        $this->assertSame(1, $this->told);
    }

    /**
     * @param list<array{int, string, bool}> $books
     */
    #[TestWith(['no-such-library', [[1, '/Saga/Vol 1.epub', false], [2, '/Saga/Vol 2.epub', true]]])]
    #[TestWith(['unmounted', [[1, '/Saga/Vol 1.epub', false], [2, '/Saga/Vol 2.epub', true]]])]
    #[TestWith(['unmounted', []])]
    public function testALibraryThatCannotBeReachedChangesNothing(string $folder, array $books): void
    {
        $this->library->setBasePath($this->fixture->path($folder));
        $shelf = $this->shelf('/Saga', false);

        try {
            $this->check($books);
            $this->fail('It must say that the library cannot be reached.');
        } catch (LibraryUnavailableException) {
        }

        $this->assertSame([[], 0, 0, false], [$this->written, $this->flushes, $this->told, $shelf->isMissing()]);
    }

    private function shelf(string $path, bool $missing): Shelf
    {
        $shelf = new Shelf()->setName(substr($path, 1))->setPath($path)->setMissing($missing);
        // It adds a shelf to the library
        $this->library->addBook($shelf);

        return $shelf;
    }

    /**
     * @param list<array{int, string, bool}> $books id, path, whether it was missing
     *
     * @return list<int>
     */
    private function check(array $books): array
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('getFilePaths')->willReturn(array_map(static fn (array $book): array => array_combine(['id', 'url', 'missing'], $book), $books));
        $repository->method('setMissing')->willReturnCallback(function (array $ids, bool $missing): void {
            if ($ids !== []) {
                $this->written[] = [$ids, $missing];
            }
        });
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('library')->willReturnCallback(function (): void {
            ++$this->told;
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        return new FileChecker($repository, new BookFileLocator(), $publisher, $entityManager)->check($this->library);
    }
}
