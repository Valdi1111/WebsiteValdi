<?php

namespace App\Tests\BooksBundle\Service\Relink;

use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Relink\BookRelinker;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Relink" of a book whose file was renamed or moved: what it can be now, what its row takes, what happens to the row of a
 * book that was added for the new file, and what is refused.
 */
class BookRelinkerTest extends KernelTestCase
{
    use RelinkTestTrait;

    public function testAFileThatIsNotRegistered(): void
    {
        $saga = $this->shelf('Saga', '/Saga');
        $gone = $this->book('/Old/Vol 1.epub', $this->shelf('Old', '/Old'), ['Ann' => 0.5])->setMissing(true);
        $this->annotate($gone, 'Ann', 'old');
        $this->file('/Saga/Part 1/Vol 01.epub');

        $this->bookRelinker()->relink($gone, '/Saga//Part 1/Vol 01.epub');

        $this->assertSame([[$gone->getId(), '/Saga/Part 1/Vol 01.epub', $saga->getId(), 0]], $this->rows('book', 'id', 'url', 'shelf_id', 'missing'));
        $this->assertSame([[$gone->getId(), $this->users['Ann']->getId(), 0.5]], $this->rows('book_progress', 'book_id', 'user_id', 'fraction'));
        $this->assertSame([[[$gone->getId()]], 1, []], [$this->refreshed, $this->told, $this->removedImages]);
    }

    public function testAFileRightInTheLibraryIsInNoShelf(): void
    {
        $gone = $this->book('/Saga/Vol 1.epub', $this->shelf('Saga', '/Saga'));
        $this->file('/Vol 1.epub');

        $this->bookRelinker()->relink($gone, '/Vol 1.epub');

        $this->assertSame([['/Vol 1.epub', null]], $this->rows('book', 'url', 'shelf_id'));
    }

    public function testABookThatWasAddedForTheNewFile(): void
    {
        $gone = $this->book('/Vol 1.epub', null, ['Ann' => 0.9, 'Bob' => 0.5])->setMissing(true);
        $added = $this->book('/Vol 01.epub', null, ['Ann' => 0.0, 'Bob' => 0.1]);
        [$id, $addedId] = [$gone->getId(), $added->getId()];
        $this->annotate($gone, 'Ann', 'old');
        $this->annotate($added, 'Bob', 'new');
        $this->edit($added, false);
        $this->file('/Vol 01.epub');

        $this->bookRelinker()->relink($gone, $addedId);

        $this->assertSame([[$id, '/Vol 01.epub', 0]], $this->rows('book', 'id', 'url', 'missing'));
        $this->assertSame([[$id]], $this->rows('book_metadata', 'book_id'));
        $this->assertSame([
            // "Add books" made the other one, at the very start
            [$id, $this->users['Ann']->getId(), 0.9, '/Vol 1.epub 0.9'],
            [$id, $this->users['Bob']->getId(), 0.1, '/Vol 01.epub 0.1'],
        ], $this->rows('book_progress', 'book_id', 'user_id', 'fraction', 'position'));
        $this->assertSame([[$id, 'new'], [$id, 'old']], $this->rows('book_bookmark', 'book_id', 'cfi'));
        $this->assertSame([[$id, 'new'], [$id, 'old']], $this->rows('book_note', 'book_id', 'cfi'));
        $this->assertSame([], $this->rows('book_edit_session', 'book_id'));
        $this->assertDirectoryDoesNotExist($this->fixture->path("editor/$addedId"));
        $this->assertSame([[[$id]], 1, [(string) $addedId]], [$this->refreshed, $this->told, $this->removedImages]);
    }

    #[TestWith([0.0, 0.9], 'added, never opened')]
    #[TestWith([0.002, 0.9], 'opened and closed')]
    #[TestWith([0.02, 0.02], 'read a little')]
    #[TestWith([1.0, 1.0], 'marked as read')]
    public function testWhichOfTwoPositionsCounts(float $new, float $kept): void
    {
        $gone = $this->book('/Vol 1.epub', null, ['Ann' => 0.9]);
        $added = $this->book('/Vol 01.epub', null, ['Ann' => $new]);
        $this->file('/Vol 01.epub');

        $this->bookRelinker()->relink($gone, $added->getId());

        $this->assertSame([[$gone->getId(), $kept]], $this->rows('book_progress', 'book_id', 'fraction'));
    }

    public function testAReaderOfTheNewFileOnly(): void
    {
        $gone = $this->book('/Vol 1.epub');
        $added = $this->book('/Vol 01.epub', null, ['Ann' => 0.0, 'Bob' => 1.0]);
        $this->file('/Vol 01.epub');

        $this->bookRelinker()->relink($gone, $added->getId());

        $this->assertSame([[$gone->getId(), $this->users['Ann']->getId(), 0.0], [$gone->getId(), $this->users['Bob']->getId(), 1.0]], $this->rows('book_progress', 'book_id', 'user_id', 'fraction'));
    }

    public function testChangesOfTheEditorThatAreNotSaved(): void
    {
        $gone = $this->book('/Vol 1.epub', null, ['Ann' => 0.5]);
        $added = $this->book('/Vol 01.epub', null, ['Ann' => 0.1], 'A Tale');
        $this->file('/Vol 01.epub');
        $this->edit($added, true);

        $this->assertRefused(Response::HTTP_CONFLICT, '“A Tale” has changes in the EPUB editor that are not saved', fn () => $this->bookRelinker()->relink($gone, $added->getId()));

        $this->assertSame([[$gone->getId(), '/Vol 1.epub'], [$added->getId(), '/Vol 01.epub']], $this->rows('book', 'id', 'url'));
        $this->assertSame([[$added->getId()]], $this->rows('book_edit_session', 'book_id'));
        $this->assertFileExists($this->fixture->path("editor/{$added->getId()}/content/a.xhtml"));
        $this->assertSame([[], 0], [$this->refreshed, $this->told]);
    }

    public function testAddBooksThatIsRunning(): void
    {
        $gone = $this->book('/Vol 1.epub');
        $this->file('/Vol 01.epub');
        $adding = $this->adding->of($this->library);
        $run = $adding->queue();

        // The worker looked for a book with the path of its file before it reads the file: it would add it once more
        $this->assertRefused(Response::HTTP_CONFLICT, '“Add books” is running', fn () => $this->bookRelinker()->relink($gone, '/Vol 01.epub'));
        $this->assertSame([[], 0], [$this->refreshed, $this->told]);

        $adding->save(['status' => 'completed'] + $run);
        $this->bookRelinker()->relink($gone, '/Vol 01.epub');

        $this->assertSame([[$gone->getId(), '/Vol 01.epub']], $this->rows('book', 'id', 'url'));
    }

    public function testTheEditorOfTheBookThatIsGone(): void
    {
        foreach (['Vol 1' => true, 'Vol 2' => false] as $name => $changed) {
            $gone = $this->book("/$name.epub");
            $this->edit($gone, $changed);
            $this->file("/New $name.epub");

            $this->bookRelinker()->relink($gone, "/New $name.epub");

            $this->assertSame($changed, is_dir($this->fixture->path("editor/{$gone->getId()}")), 'Only changes are kept: the rest is a copy of the old file');
        }
        $this->assertCount(1, $this->rows('book_edit_session', 'book_id'));
    }

    public function testWhatCannotBeRelinked(): void
    {
        foreach (['/Here.epub', '/New.epub', '/notes.txt', '/' . str_repeat('a', 249) . '.epub', '/' . str_repeat('ab/', 100) . 'a.epub'] as $path) {
            $this->file($path);
        }
        $here = $this->book('/Here.epub');
        $gone = $this->book('/Gone.epub');
        $goneToo = $this->book('/Gone too.epub');

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'It is on the disk', fn () => $this->bookRelinker()->relink($here, '/New.epub'));
        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'It is on the disk', fn () => $this->bookRelinker()->candidates($here));
        foreach ([$gone->getId(), $goneToo->getId(), 999, '/Nothing.epub', '/notes.txt', '/../secret.epub', '', '/' . str_repeat('ab/', 100) . 'a.epub'] as $target) {
            $this->assertRefused(Response::HTTP_NOT_FOUND, 'to relink it to was not found', fn () => $this->bookRelinker()->relink($gone, $target));
        }
        $this->assertRefused(Response::HTTP_CONFLICT, 'another book of the library now', fn () => $this->bookRelinker()->relink($gone, '/Here.epub'));

        $this->library->setBasePath($this->fixture->path('no-such-library'));
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, 'may not be mounted', fn () => $this->bookRelinker()->relink($gone, '/New.epub'));
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, 'may not be mounted', fn () => $this->bookRelinker()->candidates($gone));
        $this->assertSame([[], 0], [$this->refreshed, $this->told]);
    }

    public function testAnotherFileWhoseNameDiffersOnlyInLetterCase(): void
    {
        $this->file('/saga.epub');
        $this->file('/Saga.epub');
        $this->book('/saga.epub');
        $gone = $this->book('/Gone.epub');

        $this->bookRelinker()->relink($gone, '/Saga.epub');

        $this->assertSame([['/Saga.epub'], ['/saga.epub']], $this->rows('book', 'url'));
    }

    public function testTheLikelyOnesFirst(): void
    {
        $gone = $this->book('/Saga/Saga - LN 03.epub', identifier: 'urn:3');
        $files = [
            '/Saga/Saga - LN 03 (fixed).epub', '/Saga/Saga - LN 02.epub', '/Saga/Saga - LN 04.epub', '/Other/Saga - LN 03.epub', '/Far.epub', '/New/03.epub',
        ];
        array_map($this->file(...), $files);
        $this->book('/Saga/Saga - LN 02.epub', title: 'Saga, Volume 2', identifier: 'urn:2');
        $added = $this->book('/New/03.epub', title: 'Saga, Volume 3', identifier: 'urn:3');
        $this->book('/Gone too.epub', identifier: 'urn:3');

        $candidates = $this->bookRelinker()->candidates($gone);

        $this->assertSame([
            '/New/03.epub', // The same identifier
            '/Other/Saga - LN 03.epub', // The same name
            '/Saga/Saga - LN 04.epub', '/Saga/Saga - LN 03 (fixed).epub', // Not registered, by their names
            '/Another.epub', '/Far.epub',
            '/Saga/Saga - LN 02.epub', // Another book
        ], array_column($candidates, 'path'));
        $this->assertSame(['id' => $added->getId(), 'title' => 'Saga, Volume 3', 'path' => '/New/03.epub'], $candidates[0]);
        $this->assertSame(['id' => '/Other/Saga - LN 03.epub', 'title' => 'Saga - LN 03.epub', 'path' => '/Other/Saga - LN 03.epub'], $candidates[1]);
    }

    public function testNoIdentifierIsNotTheSameOne(): void
    {
        $gone = $this->book('/Gone.epub', identifier: '');
        $this->file('/Tale.epub');
        $this->book('/Tale.epub', identifier: '');

        $this->assertSame(['/Another.epub', '/Tale.epub'], array_column($this->bookRelinker()->candidates($gone), 'path'), 'The file that is not registered first');
    }

    private function bookRelinker(): BookRelinker
    {
        return new BookRelinker(new BookFileLocator(), $this->bookRepository(), $this->shelfRepository(), $this->relinker());
    }
}
