<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookUpdatePublisher;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\BooksBundle\Service\ShelfRemover;
use App\Tests\BooksBundle\Service\Relink\RelinkTestTrait;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which books go with a shelf that is deleted, and with what of their readers.
 */
class ShelfRemoverTest extends KernelTestCase
{
    use RelinkTestTrait;

    /** @var list<int> the books whose copy in the EPUB editor was removed */
    private array $closed = [];

    public function testAShelfWhoseFolderIsGoneGoesWithItsBooks(): void
    {
        $shelf = $this->shelf('Saga', '/Saga')->setMissing(true);
        $gone = $this->book('/Saga/Vol 1.epub', $shelf, ['Ann' => 0.5, 'Bob' => 1.0]);
        $this->annotate($gone, 'Ann', 'a place');
        $id = (int) $gone->getId();
        $this->file('/Elsewhere/Vol 2.epub');
        $there = $this->book('/Elsewhere/Vol 2.epub', $shelf, ['Ann' => 0.2]);
        $other = $this->book('/Other.epub');

        $this->remover()->remove($shelf);

        $this->assertSame([], $this->rows('book_shelf', 'id'));
        $this->assertSame([[$there->getId()], [$other->getId()]], $this->rows('book', 'id'), 'One with its file stays');
        $this->assertSame([[$there->getId()]], $this->rows('book_progress', 'book_id'));
        $this->assertSame([[], []], [$this->rows('book_note', 'id'), $this->rows('book_bookmark', 'id')]);
        $this->assertSame([[(string) $id], [$id], 1], [$this->removedImages, $this->closed, $this->told]);
    }

    public function testAShelfThatIsThereLeavesItsBooks(): void
    {
        $shelf = $this->shelf('Saga', '/Saga');
        $book = $this->book('/Saga/Vol 1.epub', $shelf, ['Ann' => 0.5])->setMissing(true);
        $covers = array_map(static fn (int $id): string => "shelves/$id/0123456789abcdef", [(int) $shelf->getId(), 99]);
        foreach ($covers as $path) {
            $this->coverStore()->write($path, 'cover');
        }

        $this->remover()->remove($shelf);

        $this->assertSame([false, true], array_map($this->coverStore()->has(...), $covers), 'The cover chosen for it goes too');

        $this->assertSame([[], [[$book->getId()]], 1], [$this->rows('book_shelf', 'id'), $this->rows('book', 'id'), count($this->rows('book_progress', 'book_id'))]);
        $this->assertSame([], $this->removedImages);
    }

    public function testAFolderThatCameBack(): void
    {
        $shelf = $this->shelf('Saga', '/Saga')->setMissing(true);
        $book = $this->book('/Saga/Vol 1.epub', $shelf)->setMissing(true);
        $this->file('/Saga/Vol 2.epub');

        $this->remover()->remove($shelf);

        $this->assertSame([[], [[$book->getId()]]], [$this->rows('book_shelf', 'id'), $this->rows('book', 'id')]);
    }

    public function testALibraryThatCannotBeReached(): void
    {
        $shelf = $this->shelf('Saga', '/Saga')->setMissing(true);
        $this->book('/Saga/Vol 1.epub', $shelf);
        $this->library->setBasePath($this->fixture->path('nowhere'));

        try {
            $this->remover()->remove($shelf);
            $this->fail('Nothing can be said of its files.');
        } catch (LibraryUnavailableException) {
            $this->assertSame([1, 1], [count($this->rows('book_shelf', 'id')), count($this->rows('book', 'id'))]);
        }
    }

    private function coverStore(): CoverStore
    {
        return new CoverStore($this->fixture->path('covers'), $this->createStub(CacheManager::class));
    }

    private function remover(): ShelfRemover
    {
        $editor = $this->createStub(BookEditor::class);
        $editor->method('removeWorkingCopy')->willReturnCallback(function (int $id): void {
            $this->closed[] = $id;
        });
        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (string $path): void {
            $this->removedImages[] = $path;
        });
        $publisher = $this->createStub(BookUpdatePublisher::class);
        $publisher->method('library')->willReturnCallback(function (): void {
            ++$this->told;
        });

        return new ShelfRemover(new BookFileLocator(), $this->bookRepository(), $editor, $cacheManager, $publisher, $this->coverStore(), $this->entityManager);
    }
}
