<?php

namespace App\Tests\BooksBundle\Service\Relink;

use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Relink\ShelfRelinker;
use App\BooksBundle\Service\ShelfCreator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Relink" of a shelf whose folder was renamed: which folders it can be now, which files its books take, and what happens to
 * the shelf that the new folder has already.
 */
class ShelfRelinkerTest extends KernelTestCase
{
    use RelinkTestTrait;

    public function testAFolderWithoutShelf(): void
    {
        $gone = $this->shelf('My saga', '/Saga')->setMissing(true);
        $ids = [];
        foreach (['Vol 1.epub', 'Part 2/Vol 1.epub', 'Part 2/Vol 5.epub', 'Extra.epub', 'Lost.epub'] as $name) {
            $ids[$name] = $this->book("/Saga/$name", $gone, ['Ann' => 0.5])->setMissing(true)->getId();
        }
        foreach (['Vol 1.epub', 'Part 2/Vol 1.epub', 'Second part/Vol 5.epub', 'A/Extra.epub', 'B/Extra.epub', 'New.epub'] as $name) {
            $this->file("/The saga/$name");
        }
        $registered = $this->book('/The saga/New.epub');

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([[$gone->getId(), 'My saga', '/The saga', 0]], $this->rows('book_shelf', 'id', 'name', 'path', 'missing'));
        $this->assertSame([
            // Two files have the name of the first one, none the one of the second
            ['/Saga/Extra.epub', $ids['Extra.epub'], $gone->getId(), 1],
            ['/Saga/Lost.epub', $ids['Lost.epub'], $gone->getId(), 1],
            ['/The saga/New.epub', $registered->getId(), $gone->getId(), 0],
            ['/The saga/Part 2/Vol 1.epub', $ids['Part 2/Vol 1.epub'], $gone->getId(), 0],
            // The same name, in another place
            ['/The saga/Second part/Vol 5.epub', $ids['Part 2/Vol 5.epub'], $gone->getId(), 0],
            ['/The saga/Vol 1.epub', $ids['Vol 1.epub'], $gone->getId(), 0],
        ], $this->rows('book', 'url', 'id', 'shelf_id', 'missing'));
        $this->assertCount(5, $this->rows('book_progress', 'book_id'));
        $this->assertEqualsCanonicalizing([$ids['Vol 1.epub'], $ids['Part 2/Vol 1.epub'], $ids['Part 2/Vol 5.epub']], $this->refreshed[0]);
        $this->assertSame([1, 1], [count($this->refreshed), $this->told]);
    }

    public function testAFolderThatHasAShelfAlready(): void
    {
        $gone = $this->shelf('Saga', '/Saga')->setRanobedbId(5)->setMissing(true);
        $new = $this->shelf('The saga', '/The saga')->setRanobedbId(6);
        $first = $this->book('/Saga/Vol 1.epub', $gone, ['Ann' => 0.5]);
        $added = $this->book('/The saga/Vol 1.epub', $new, ['Ann' => 0.2, 'Bob' => 1.0]);
        $this->annotate($added, 'Bob', 'new');
        $other = $this->book('/The saga/Vol 2.epub', $new);
        // Its file is in another place, but it is in the shelf
        $moved = $this->book('/Elsewhere/Vol 9.epub', $new);
        $this->file('/The saga/Vol 1.epub');
        $this->file('/The saga/Vol 2.epub');
        $this->entityManager->flush();
        $addedId = $added->getId();
        // As a request that has read the shelves of the library
        $this->assertCount(2, $this->library->getShelves());

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([[$gone->getId(), 'Saga', '/The saga', 5]], $this->rows('book_shelf', 'id', 'name', 'path', 'ranobedb_id'));
        $this->assertSame([
            [$first->getId(), '/The saga/Vol 1.epub', $gone->getId()],
            [$other->getId(), '/The saga/Vol 2.epub', $gone->getId()],
            [$moved->getId(), '/Elsewhere/Vol 9.epub', $gone->getId()],
        ], $this->rows('book', 'id', 'url', 'shelf_id'));
        $this->assertSame([[$first->getId(), 0.2], [$first->getId(), 1.0]], $this->rows('book_progress', 'book_id', 'fraction'));
        $this->assertSame([[$first->getId()]], $this->rows('book_note', 'book_id'));
        $this->assertSame([[[$first->getId()]], [(string) $addedId]], [$this->refreshed, $this->removedImages]);
    }

    public function testTheSeriesOfTheOtherShelfWhenThisOneHasNone(): void
    {
        $gone = $this->shelf('Saga', '/Saga');
        $new = $this->shelf('The saga', '/The saga')->setRanobedbId(6)->setReleases([['title' => 'Volume 1', 'date' => 20200101]]);
        $this->file('/The saga/Vol 1.epub');

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([6, $new->getReleases()], [$gone->getRanobedbId(), $gone->getReleases()]);
        $this->assertSame([], $this->refreshed, 'No book was matched');
        $this->assertSame(1, $this->told);
    }

    public function testOnlyTheLetterCaseOfTheFolderChanged(): void
    {
        $gone = $this->shelf('Saga', '/Saga')->setMissing(true);
        $book = $this->book('/Saga/Vol 1.epub', $gone);
        $this->file('/saga/Vol 1.epub');

        $this->shelfRelinker()->relink($gone, '/saga');

        $this->assertSame([[$gone->getId(), '/saga', 0]], $this->rows('book_shelf', 'id', 'path', 'missing'));
        $this->assertSame([[$book->getId(), '/saga/Vol 1.epub']], $this->rows('book', 'id', 'url'));
    }

    public function testChangesOfTheEditorThatAreNotSaved(): void
    {
        $gone = $this->shelf('Saga', '/Saga');
        $new = $this->shelf('The saga', '/The saga');
        foreach (['Vol 1', 'Vol 2'] as $name) {
            $this->book("/Saga/$name.epub", $gone);
            $this->file("/The saga/$name.epub");
            $added = $this->book("/The saga/$name.epub", $new);
        }
        $this->edit($added, true);

        $this->assertRefused(Response::HTTP_CONFLICT, 'are not saved', fn () => $this->shelfRelinker()->relink($gone, '/The saga'));

        $this->assertCount(4, $this->rows('book', 'id'));
        $this->assertSame([['/Saga'], ['/The saga']], $this->rows('book_shelf', 'path'));
        $this->assertSame([[], 0], [$this->refreshed, $this->told]);
    }

    public function testWhatCannotBeRelinked(): void
    {
        $here = $this->shelf('Here', '/Here');
        $this->file('/Here/Vol 1.epub');
        $this->file('/THERE/Vol 1.epub');
        $this->file('/New/Deeper/Vol 1.epub');
        $this->shelf('There', '/There');
        $gone = $this->shelf('Gone', '/Gone');

        $this->assertRefused(Response::HTTP_UNPROCESSABLE_ENTITY, 'It is on the disk', fn () => $this->shelfRelinker()->relink($here, '/New'));
        foreach (['/Nothing', '/New/Deeper', '/', '', '/..', '/Another.epub', '/Gone'] as $target) {
            $this->assertRefused(Response::HTTP_NOT_FOUND, 'was not found at the root of the library', fn () => $this->shelfRelinker()->relink($gone, $target));
        }
        $this->assertRefused(Response::HTTP_CONFLICT, 'The shelf “There” is in the way', fn () => $this->shelfRelinker()->relink($gone, '/THERE'));
        $this->library->setBasePath($this->fixture->path('no-such-library'));
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, 'may not be mounted', fn () => $this->shelfRelinker()->relink($gone, '/New'));
        $this->assertRefused(Response::HTTP_SERVICE_UNAVAILABLE, 'may not be mounted', fn () => $this->shelfRelinker()->candidates($gone));
    }

    public function testTheFoldersWithTheMostFilesInCommonFirst(): void
    {
        $gone = $this->shelf('Saga', '/Saga');
        $this->book('/Saga/Vol 1.epub', $gone);
        $this->book('/Saga/Part 2/Vol 2.epub', $gone);
        $this->shelf('The same saga', '/New');
        foreach (['/A/Vol 1.epub', '/New/Vol 1.epub', '/New/Vol 2.epub', '/New/Vol 3.epub', '/Nothing/Tale.epub', '/New/cover.jpg', '/Images/cover.jpg'] as $path) {
            $this->file($path);
        }

        $this->assertSame([
            ['id' => '/New', 'title' => 'The same saga', 'path' => '/New', 'files_count' => 3, 'matches' => 2],
            ['id' => '/A', 'title' => 'A', 'path' => '/A', 'files_count' => 1, 'matches' => 1],
            ['id' => '/Nothing', 'title' => 'Nothing', 'path' => '/Nothing', 'files_count' => 1, 'matches' => 0],
        ], $this->shelfRelinker()->candidates($gone));
    }

    private function shelfRelinker(): ShelfRelinker
    {
        $creator = new ShelfCreator($this->entityManager, new BookFileLocator(), $this->bookRepository(), $this->shelfRepository(), $this->createStub(BookCoverUrlGenerator::class));

        return new ShelfRelinker(new BookFileLocator(), $this->bookRepository(), $this->shelfRepository(), $creator, $this->relinker(), $this->entityManager);
    }
}
