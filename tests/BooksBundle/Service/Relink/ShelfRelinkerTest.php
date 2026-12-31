<?php

namespace App\Tests\BooksBundle\Service\Relink;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfMetadata;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\BookCoverUrlGenerator;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\BooksBundle\Service\Relink\RelinkedMetadata;
use App\BooksBundle\Service\Relink\ShelfRelinker;
use App\BooksBundle\Service\ShelfCreator;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\Tests\BooksBundle\ShelfSeriesTestTrait;
use Doctrine\Persistence\ManagerRegistry;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Relink" of a shelf whose folder was renamed: which folders it can be now, which files its books take, and what happens to
 * the shelf that the new folder has already, with its match, what an admin wrote for it and its cover.
 */
class ShelfRelinkerTest extends KernelTestCase
{
    use RelinkTestTrait;
    use ShelfSeriesTestTrait;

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
        $new = $this->shelf('The saga', '/The saga');
        self::addSeries($new, 6, 'The saga', ['Volume 1' => 20200101]);
        self::addSeries($new, 7, 'A side story', relation: 'side story');
        $this->file('/The saga/Vol 1.epub');

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([6, [[6, 'main', ['Volume 1']], [7, 'side story', []]]], [$gone->getRanobedbId(), self::seriesOf($gone)]);
        $this->assertSame([[$gone->getId(), 6], [$gone->getId(), 7]], $this->rows('book_shelf_series', 'shelf_id', 'ranobedb_id'));
        $this->assertSame([], $this->refreshed, 'No book was matched');
        $this->assertSame(1, $this->told);
    }

    public function testTheSubFoldersOfTheOtherShelf(): void
    {
        $gone = $this->shelf('Saga', '/Saga');
        self::addSeries($gone, 5, 'Saga');
        $gone->findOrNewPart('Part 1')->setTranslationGroup('Mine');
        $new = $this->shelf('The saga', '/The saga');
        self::addSeries($new, 6, 'The saga', ['Volume 1' => 20200101]);
        self::addSeries($new, 7, 'A side story', relation: 'side story');
        self::addSeries($new, 8, 'Of the first part', relation: '')->setRelation(null);
        $new->findOrNewPart('Part 1')->setRanobedbId(8)->setTranslationGroup('Theirs');
        $new->findOrNewPart('Part 2')->setRanobedbId(6)->setMangabakaId(84752)->edit('Theirs', [], [], [], null, null);
        $new->findOrNewPart('Side')->setOriginalUrl('https://example.org/side');
        $this->file('/The saga/Vol 1.epub');
        $this->entityManager->flush();

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([
            [$gone->getId(), 'Part 1', null, 'Mine', null, null, '[]'],
            [$gone->getId(), 'Part 2', 6, null, 84752, 'Theirs', '["description"]'],
            [$gone->getId(), 'Side', null, null, null, null, '[]'],
        ], $this->rows('book_shelf_part', 'shelf_id', 'folder', 'ranobedb_id', 'translation_group', 'mangabaka_id', 'description', 'locked_fields'));
        $this->assertSame([[5, 'main', []], [6, null, ['Volume 1']]], self::seriesOf($gone), 'The main series of the other one is only the one of that sub-folder');
    }

    public function testASubFolderThatOnlyTheOtherShelfHasCorrected(): void
    {
        $gone = $this->shelf('Saga', '/Saga');
        $new = $this->shelf('The saga', '/The saga');
        foreach ([$gone, $new] as $index => $shelf) {
            foreach (['Part 1', 'Part 2'] as $folder) {
                $shelf->findOrNewPart($folder)->setMangabakaId($index + 1)->fill(new MetadataSeries($index + 1, 'Saga', year: 2006, description: 'Found'), new \DateTimeImmutable('2026-01-02'));
            }
        }
        self::addSeries($new, 8, 'Of the second part', relation: '')->setRelation(null);
        $new->findPart('Part 2')->setRanobedbId(8)->setOriginalUrl('https://example.org/theirs')->edit('Theirs', [], [], [], null, 2006);
        $this->file('/The saga/Vol 1.epub');
        // The first two rows are the ones of the shelf that stays
        $ids = array_column($this->rows('book_shelf_part', 'id'), 0);

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([
            [$ids[0], $gone->getId(), 'Part 1', null, null, 1, 'Found', '[]'],
            [$ids[1], $gone->getId(), 'Part 2', 8, 'https://example.org/theirs', 2, 'Theirs', '["description"]'],
        ], $this->rows('book_shelf_part', 'id', 'shelf_id', 'folder', 'ranobedb_id', 'original_url', 'mangabaka_id', 'description', 'locked_fields'), 'A refresh reads again what was found here');
        $this->assertSame([[8, null, []]], self::seriesOf($gone));
    }

    /**
     * @return iterable<string, array{string, bool, string, 3?: int}> the name of the shelf that stays, whether it is locked,
     *         its name after, and its series on RanobeDB when it has one
     */
    public static function names(): iterable
    {
        yield 'the one of the folder' => ['Saga', false, 'Spice and Wolf'];
        yield 'a title that was taken' => ['The Saga', false, 'Spice and Wolf'];
        yield 'one that an admin wrote before there were locks' => ['My saga', false, 'My saga'];
        yield 'a locked one' => ['Saga', true, 'Saga'];
        yield 'the title of another series' => ['The Saga', false, 'The Saga', 5];
    }

    #[DataProvider('names')]
    public function testTheMatchOfTheOtherShelfWhenThisOneHasNone(string $old, bool $isLocked, string $name, ?int $ranobedbId = null): void
    {
        $gone = $this->shelf($old, '/Saga')->setRanobedbId($ranobedbId);
        $own = $this->metadata($gone)->edit(null, ['Me'], [], [], null, null)->setProviderTitle('The Saga')->setMatch(false, new \DateTimeImmutable('2026-01-01'));
        if ($isLocked) {
            $own->lock('title');
        }
        $new = $this->shelf('Spice and Wolf', '/The saga')->setMangabakaId(84752)->setRanobedbId(677);
        $this->metadata($new)->fill(new MetadataSeries(84752, 'Spice and Wolf', year: 2006, authors: ['Isuna Hasekura']), new \DateTimeImmutable('2026-01-02'))->setMatch(true, new \DateTimeImmutable('2026-01-02'));
        $this->file('/The saga/Vol 1.epub');
        $this->entityManager->flush();

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([[$gone->getId(), $name, '/The saga', 84752]], $this->rows('book_shelf', 'id', 'name', 'path', 'mangabaka_id'));
        $this->assertSame([[$gone->getId(), 2006, '["Me"]', 1, $name === 'Spice and Wolf' ? $name : 'The Saga', $isLocked ? '["title","authors"]' : '["authors"]']], $this->rows('book_shelf_metadata', 'shelf_id', 'year', 'authors', 'match_manual', 'provider_title', 'locked_fields'), 'What an admin wrote here stays');
    }

    public function testWhatAnAdminWroteForTheOtherShelf(): void
    {
        $gone = $this->shelf('Saga', '/Saga')->setMangabakaId(1)->setOriginalUrl('https://example.org/mine');
        $this->metadata($gone)->fill(new MetadataSeries(1, 'Saga', year: 2006))->edit('Mine', [], [], [], null, 2006);
        $new = $this->shelf('Their saga', '/The saga')->setMangabakaId(2)->setOriginalUrl('https://example.org/theirs')->setTranslationGroup('Some group');
        $this->metadata($new)->fill(new MetadataSeries(2, 'Another'))->edit('Theirs', ['Someone'], [], [], null, null)->lock('title');
        $this->chooseCover($new, 'their cover');
        $newId = $new->getId();
        $this->file('/The saga/Vol 1.epub');
        $this->entityManager->flush();

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([[$gone->getId(), 'Their saga', 1, 'https://example.org/mine', 'Some group']], $this->rows('book_shelf', 'id', 'name', 'mangabaka_id', 'original_url', 'translation_group'), 'The name they wrote, and the match of the one that stays');
        $this->assertSame([[$gone->getId(), 'Mine', '["Someone"]', 2006, '["title","description","authors","cover"]']], $this->rows('book_shelf_metadata', 'shelf_id', 'description', 'authors', 'year', 'locked_fields'), 'Where both wrote something, this one counts');
        $version = CoverStore::version('their cover');
        $this->assertSame(['their cover', false], [$this->covers()->read("shelves/{$gone->getId()}/$version"), $this->covers()->has("shelves/$newId/$version")]);
        $this->assertDirectoryDoesNotExist($this->fixture->path("covers/shelves/$newId"));
    }

    public function testBothShelvesHaveAChosenCover(): void
    {
        $gone = $this->shelf('Saga', '/Saga');
        $new = $this->shelf('The saga', '/The saga');
        foreach ([[$gone, 'mine'], [$new, 'theirs']] as [$shelf, $image]) {
            $this->chooseCover($shelf, $image);
        }
        $newId = $new->getId();
        $this->file('/The saga/Vol 1.epub');
        $this->entityManager->flush();

        $this->shelfRelinker()->relink($gone, '/The saga');

        $this->assertSame([[$gone->getId(), 'Saga']], $this->rows('book_shelf', 'id', 'name'));
        $this->assertSame([[CoverStore::version('mine')]], $this->rows('book_shelf_metadata', 'cover_version'));
        $this->assertSame('mine', $this->covers()->read("shelves/{$gone->getId()}/" . CoverStore::version('mine')));
        $this->assertDirectoryDoesNotExist($this->fixture->path("covers/shelves/$newId"));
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

    private function metadata(Shelf $shelf): ShelfMetadata
    {
        return $this->metadataRepository()->findOrNew($shelf);
    }

    private function chooseCover(Shelf $shelf, string $image): void
    {
        $metadata = $this->metadata($shelf)->setCover(CoverSource::Upload, CoverStore::version($image))->lock('cover');
        $this->covers()->write((string) $metadata->getCoverPath(), $image);
    }

    private function metadataRepository(): ShelfMetadataRepository
    {
        return new ShelfMetadataRepository($this->createConfiguredStub(ManagerRegistry::class, ['getManagerForClass' => $this->entityManager]));
    }

    private function covers(): CoverStore
    {
        return new CoverStore($this->fixture->path('covers'), $this->createStub(CacheManager::class));
    }

    private function shelfRelinker(): ShelfRelinker
    {
        $creator = new ShelfCreator($this->entityManager, new BookFileLocator(), $this->bookRepository(), $this->shelfRepository(), $this->createStub(BookCoverUrlGenerator::class));

        return new ShelfRelinker(new BookFileLocator(), $this->bookRepository(), $this->shelfRepository(), $creator, $this->relinker(), new RelinkedMetadata($this->metadataRepository(), $this->covers(), $this->entityManager), $this->covers(), $this->entityManager);
    }
}
