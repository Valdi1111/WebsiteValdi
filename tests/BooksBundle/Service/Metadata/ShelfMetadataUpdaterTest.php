<?php

namespace App\Tests\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\ShelfPart;
use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\Tests\BooksBundle\ShelfMetadataTestTrait;
use App\Tests\CoreBundle\TestImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * What MangaBaka and RanobeDB change in a shelf and in its sub-folders, what the locks keep, and a match that changes.
 */
class ShelfMetadataUpdaterTest extends TestCase
{
    use ShelfMetadataTestTrait;

    /** The one of RanobeDB: on MangaBaka it is "Spice & Wolf" */
    private const string TITLE = 'Spice and Wolf';

    public function testANewMatch(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        self::addSeries($shelf, 677, 'Spice and Wolf', ['Vol. 1' => 20091215]);

        $this->updater()->update($shelf, 84752);

        $metadata = $this->metadata[5];
        $this->assertSame([84752, 'Folder', null], [$shelf->getMangabakaId(), $shelf->getName(), $metadata->getProviderTitle()], 'The name comes from RanobeDB only');
        $this->assertSame([MetadataStatus::Releasing, 2006, 'novel', 24, 87.0], [$metadata->getStatus(), $metadata->getYear(), $metadata->getType(), $metadata->getTotalVolumes(), $metadata->getRating()]);
        $this->assertSame([['Isuna Hasekura'], ['Juu Ayakura'], ['Fantasy', 'Supernatural']], [$metadata->getAuthors(), $metadata->getArtists(), $metadata->getGenres()]);
        $this->assertStringStartsWith('The life of a traveling merchant', (string) $metadata->getDescription());
        $this->assertStringStartsWith('https://cdn.mangabaka.org/', (string) $metadata->getProviderCover());
        $this->assertEquals([$this->clock->now(), $this->clock->now()], [$metadata->getFetched(), $metadata->getMatchTried()]);
        $this->assertSame([false, []], [$metadata->isMatchManual(), $metadata->getLockedFields()]);
        $this->assertSame([[677, 'main', ['Vol. 1']]], self::seriesOf($shelf), 'It is the one of RanobeDB');
    }

    /**
     * @return iterable<string, array{string, string, string}> the name, the last title, the name after
     */
    public static function names(): iterable
    {
        yield 'the one of the folder' => ['Folder', 'Old title', 'Spice and Wolf'];
        yield 'the last title' => ['Old title', 'Old title', 'Spice and Wolf'];
        yield 'another one, from before the locks' => ['My name', 'Old title', 'My name'];
    }

    #[DataProvider('names')]
    public function testTheTitleOfRanobeDb(string $name, string $last, string $expected): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752, 677)->setName($name);
        $this->metadataRepository()->findOrNew($shelf)->setProviderTitle($last);

        $this->updater()->rename($shelf, self::TITLE);
        $this->updater()->update($shelf, 84752);

        $this->assertSame([$expected, self::TITLE], [$shelf->getName(), $this->metadata[5]->getProviderTitle()]);
    }

    public function testTheMatchDoesNotChangeTheName(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 677);
        $this->updater()->rename($shelf, self::TITLE);

        $this->updater()->update($shelf, 85198);
        $this->updater()->update($shelf, 84752, manual: true);
        $this->updater()->unmatch($shelf);

        $this->assertSame([self::TITLE, self::TITLE], [$shelf->getName(), $this->metadata[5]->getProviderTitle()]);
    }

    public function testANameFromBeforeTheLocksThatIsAlsoTheTitle(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 677)->setName(self::TITLE);

        $this->updater()->rename($shelf, self::TITLE);
        $this->updater()->forgetSeries($shelf);

        $this->assertSame(self::TITLE, $shelf->getName(), 'It did not come from the series');

        $this->metadata[5]->lock('title');
        $this->updater()->rename($shelf, self::TITLE);
        $this->metadata[5]->unlock('title');
        $this->updater()->rename($shelf, 'Another title');

        $this->assertSame('Another title', $shelf->getName(), 'Without its lock it follows the title');
    }

    public function testALockedName(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752)->setName('My name');
        $this->metadataRepository()->findOrNew($shelf)->lock('title', 'year');

        $this->updater()->rename($shelf, self::TITLE);
        $this->updater()->update($shelf, 84752, replaceLocked: true);
        $this->assertSame(['My name', ['title']], [$shelf->getName(), $this->metadata[5]->getLockedFields()], 'MangaBaka has nothing to put in its place');

        $this->updater()->rename($shelf, self::TITLE, replaceLocked: true);
        $this->assertSame([self::TITLE, []], [$shelf->getName(), $this->metadata[5]->getLockedFields()]);
    }

    public function testATitleThatAnotherShelfHas(): void
    {
        $shelf = $this->addShelf(5, 'Folder')->setName('Old title');
        $this->metadataRepository()->findOrNew($shelf)->setProviderTitle('Old title');
        $other = $this->addShelf(6, 'spice and wolf');

        $this->updater()->rename($shelf, self::TITLE);
        $this->assertSame('Old title', $shelf->getName());

        $other->setName('Another');
        $this->updater()->rename($shelf, self::TITLE);
        $this->assertSame(self::TITLE, $shelf->getName(), 'It still follows the title');
    }

    public function testTheStatusOfRanobeDbCountsMore(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        self::addSeries($shelf, 677, self::TITLE)->fill(self::ranobeDb(677, self::TITLE, status: 'completed'));

        $this->updater()->update($shelf, 84752);
        $this->assertSame(MetadataStatus::Completed, $this->metadata[5]->getStatus(), 'It is "releasing" on MangaBaka');
        $this->updater()->unmatch($shelf);
        $this->assertSame(MetadataStatus::Completed, $this->metadata[5]->getStatus(), 'Also without a match');

        $this->metadata[5]->edit(null, [], [], [], MetadataStatus::Hiatus, null);
        $this->updater()->update($shelf, 84752, manual: true);
        $this->assertSame(MetadataStatus::Hiatus, $this->metadata[5]->getStatus(), 'It is locked');
        $this->updater()->update($shelf, 84752, replaceLocked: true);
        $this->assertSame(MetadataStatus::Completed, $this->metadata[5]->getStatus());
    }

    public function testTheStatusOfTheOldSeriesOfAShelfWithoutAMatch(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $series = self::addSeries($shelf, 677, self::TITLE)->fill(self::ranobeDb(677, self::TITLE, status: 'completed'));
        $this->updater()->unmatch($shelf);
        $this->assertSame(MetadataStatus::Completed, $this->metadata[5]->getStatus());

        $series->fill(self::ranobeDb(677, self::TITLE));
        $this->updater()->leaveUnmatched($shelf);
        $this->assertNull($this->metadata[5]->getStatus(), 'No site gives it any more');

        $this->metadata[5]->edit(null, [], [], [], MetadataStatus::Hiatus, null);
        $this->updater()->leaveUnmatched($shelf);
        $this->assertSame(MetadataStatus::Hiatus, $this->metadata[5]->getStatus(), 'It is locked');
    }

    public function testTheMatchOfASubFolder(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 85198);
        self::addSeries($shelf, 677, self::TITLE)->fill(self::ranobeDb(677, self::TITLE, status: 'completed'));

        $this->updater()->update($shelf, 84752, manual: true, folder: 'Part 2');

        $part = $shelf->findPart('Part 2');
        $this->assertSame([84752, true, 2006, MetadataStatus::Releasing], [$part->getMangabakaId(), $part->isMatchManual(), $part->getYear(), $part->getStatus()], 'The status of MangaBaka: it is about the part');
        $this->assertSame([85198, []], [$shelf->getMangabakaId(), $this->metadata], 'The shelf has its own');

        $part->edit('Mine', [], [], [], null, 2006);
        $this->updater()->update($shelf, 85198, folder: 'Part 2');
        $this->assertSame([84752, 'Mine'], [$part->getMangabakaId(), $part->getDescription()], 'An admin chose another one');
        $this->updater()->update($shelf, 84752, replaceLocked: true, folder: 'Part 2');
        $this->assertStringStartsWith('The life of', (string) $part->getDescription());

        $part->lock('year');
        $this->updater()->unmatch($shelf, 'Part 2');
        $this->assertSame([null, true, null, 2006, [$part]], [$part->getMangabakaId(), $part->isMatchManual(), $part->getDescription(), $part->getYear(), $shelf->getParts()]);
        $this->assertSame([], $this->forgotten, 'It has no cover');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysToDropAMatch(): iterable
    {
        yield 'another match' => ['match'];
        yield 'no match' => ['unmatch'];
        yield 'another series on RanobeDB' => ['series'];
    }

    #[DataProvider('waysToDropAMatch')]
    public function testTheMatchesOfTheSubFoldersGoWithTheOneOfTheShelf(string $way): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 9);
        $this->updater()->update($shelf, 84752);
        foreach (['Found', 'Written', 'Chosen'] as $folder) {
            $this->updater()->update($shelf, 84752, manual: $folder === 'Chosen', folder: $folder);
        }
        $shelf->findPart('Written')->edit('Mine', [], [], [], null, 2006);

        match ($way) {
            'match' => $this->updater()->update($shelf, 85198, manual: true),
            'unmatch' => $this->updater()->unmatch($shelf),
            'series' => $this->updater()->forgetSeries($shelf),
        };

        $this->assertSame(['Found' => [null, null, null], 'Written' => [null, 'Mine', null], 'Chosen' => [84752, 'The life of', 2006]], array_map(static fn (ShelfPart $part): array => [
            $part->getMangabakaId(), $part->getDescription() === null ? null : substr($part->getDescription(), 0, 11), $part->getYear(),
        ], array_combine(['Found', 'Written', 'Chosen'], $shelf->getParts())), 'They were found in the wrong saga. What an admin wrote or chose stays');
    }

    public function testTheLockedFieldsStay(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752);
        $this->metadataRepository()->findOrNew($shelf)->edit('Mine', ['Me'], [], [], MetadataStatus::Completed, 1999)->unlock('year');

        $this->updater()->update($shelf, 84752);

        $metadata = $this->metadata[5];
        $this->assertSame(['Mine', ['Me'], MetadataStatus::Completed], [$metadata->getDescription(), $metadata->getAuthors(), $metadata->getStatus()]);
        $this->assertSame([2006, ['Juu Ayakura']], [$metadata->getYear(), $metadata->getArtists()], 'The other ones are read');
        $this->assertSame(['description', 'authors', 'status'], $metadata->getLockedFields());
    }

    public function testTheLockedFieldsAreReplaced(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752);
        $this->metadataRepository()->findOrNew($shelf)->edit('Mine', [], [], [], null, null);

        $this->updater()->update($shelf, 84752, replaceLocked: true);

        $this->assertSame([], $this->metadata[5]->getLockedFields());
        $this->assertStringStartsWith('The life of', (string) $this->metadata[5]->getDescription());
    }

    public function testAnEditDuringTheRequestStays(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752);
        $this->meanwhile['/v1/series/84752'] = function () use ($shelf): void {
            $shelf->setName('My name');
            $this->metadataRepository()->findOrNew($shelf)->lock('title')->edit('Mine', [], [], [], null, null);
        };

        $this->updater()->update($shelf, 84752);

        $this->assertSame(['My name', 'Mine', 2006], [$shelf->getName(), $this->metadata[5]->getDescription(), $this->metadata[5]->getYear()]);
    }

    public function testAMatchThatChangesDuringTheRequestStays(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->meanwhile['/v1/series/84752'] = static fn () => $shelf->setMangabakaId(85198);

        $this->updater()->update($shelf, 84752);

        $this->assertSame([85198, 'Folder', []], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata]);

        $this->updater()->update($shelf, 84752, manual: true);

        $this->assertSame([84752, true], [$shelf->getMangabakaId(), $this->metadata[5]->isMatchManual()], 'The one an admin chooses counts more');
    }

    public function testAnotherSeriesOnRanobeDbDuringTheRequest(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 677);
        $this->meanwhile['/v1/series/84752'] = function () use ($shelf): void {
            $this->updater()->forgetSeries($shelf);
            $shelf->setRanobedbId(9);
        };

        $this->updater()->update($shelf, 84752);

        $this->assertSame([null, 'Folder', null], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata[5]->getMatchTried()], 'The match may come from the old one');
    }

    public function testAMatchThatAnAdminRemovesMeanwhile(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->meanwhile['/v1/series/84752'] = fn () => $this->updater()->unmatch($shelf);

        $this->updater()->update($shelf, 84752);

        $this->assertSame([null, 'Folder', null], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata[5]->getFetched()]);
    }

    public function testAShelfThatIsDeletedMeanwhile(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->meanwhile['/v1/series/84752'] = function (): void {
            unset($this->shelves[5]);
        };

        $this->updater()->update($shelf, 84752);
        $this->assertSame([], $this->metadata);

        $this->expectExceptionObject(MetadataException::notFound('Shelf not found.'));
        $this->updater()->update($shelf, 84752, manual: true);
    }

    public function testAnotherMatchDropsWhatCameFromTheOldOne(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);
        $this->metadata[5]->lock('authors');
        $this->answers['/v1/series/85198'] = new JsonMockResponse(['data' => ['id' => 85198, 'state' => 'active', 'title' => 'Wolf & Parchment', 'type' => 'novel']]);

        $this->updater()->update($shelf, 85198, manual: true);

        $metadata = $this->metadata[5];
        $this->assertSame([85198, true], [$shelf->getMangabakaId(), $metadata->isMatchManual()]);
        $this->assertSame([null, null, ['Isuna Hasekura'], ['authors']], [$metadata->getDescription(), $metadata->getYear(), $metadata->getAuthors(), $metadata->getLockedFields()]);
    }

    public function testAChosenCoverGoesWithItsMatchAndAnUploadedOneStays(): void
    {
        $this->answers['https://cdn'] = self::image();
        foreach ([5, 6] as $id) {
            $this->updater()->update($this->addShelf($id, "Folder $id"), 84752);
        }
        $this->coverManager()->choose($this->shelves[5], 0);
        $this->coverManager()->upload($this->shelves[6], TestImages::content('mine', 72, 97));
        $uploaded = $this->metadata[6]->getCoverPath();
        $this->assertCount(2, $this->storedCovers());

        $this->updater()->update($this->shelves[5], 85198, manual: true);
        $this->updater()->unmatch($this->shelves[6]);

        $this->assertSame([CoverSource::Page, null, []], [$this->metadata[5]->getCoverSource(), $this->metadata[5]->getCoverPath(), $this->metadata[5]->getLockedFields()]);
        $this->assertSame([CoverSource::Upload, $uploaded, ['cover']], [$this->metadata[6]->getCoverSource(), $this->metadata[6]->getCoverPath(), $this->metadata[6]->getLockedFields()]);
        $this->assertSame([$uploaded], $this->storedCovers());

        $this->updater()->update($this->shelves[6], 84752, manual: true);
        $this->assertSame([$uploaded], $this->storedCovers(), 'It is locked');
        $this->updater()->update($this->shelves[6], 84752, replaceLocked: true);
        $this->assertSame([CoverSource::Page, []], [$this->metadata[6]->getCoverSource(), $this->storedCovers()], 'Back to the first volume');
    }

    public function testTheFirstSeriesOnRanobeDbKeepsTheMatch(): void
    {
        $this->answers['https://cdn'] = self::image();
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);
        $this->coverManager()->choose($shelf, 0);
        $cover = $this->storedCovers();
        $this->assertCount(1, $cover);

        $this->updater()->forgetSeries($shelf);
        $shelf->setRanobedbId(677);
        $this->updater()->update($shelf, 84752);

        $this->assertSame([84752, 2006], [$shelf->getMangabakaId(), $this->metadata[5]->getYear()], 'It cannot come from another series there');
        $this->assertSame([CoverSource::Provider, ['cover'], $cover], [$this->metadata[5]->getCoverSource(), $this->metadata[5]->getLockedFields(), $this->storedCovers()]);
    }

    /**
     * @return iterable<string, array{bool, ?int}> whether an admin chose the match, and the match after
     */
    public static function matchesOfTheOldSeries(): iterable
    {
        yield 'found by itself: it may come from the old series' => [false, null];
        yield 'chosen by an admin' => [true, 84752];
    }

    #[DataProvider('matchesOfTheOldSeries')]
    public function testAnotherSeriesOnRanobeDb(bool $isManual, ?int $match): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 9);
        $this->updater()->rename($shelf, 'The wrong title');
        $this->updater()->update($shelf, 84752, manual: $isManual);

        $this->updater()->forgetSeries($shelf);

        $this->assertSame([$match, 'Folder', null], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata[5]->getProviderTitle()]);
        $this->assertSame([$isManual, $isManual], [$this->metadata[5]->isMatchManual(), $this->metadata[5]->getMatchTried() !== null]);
    }

    public function testTheFirstSeriesOnRanobeDbOfAShelfThatWasNotFound(): void
    {
        $shelf = $this->addShelf(5, 'Folder')->setName('A title from before');
        $this->metadataRepository()->findOrNew($shelf)->setProviderTitle('A title from before')->setMatch(false, $this->clock->now());

        $this->updater()->forgetSeries($shelf);

        $this->assertSame(['Folder', null, null], [$shelf->getName(), $this->metadata[5]->getProviderTitle(), $this->metadata[5]->getMatchTried()], 'It is looked for again, also when the first run fails');
    }

    public function testTheNameOfTheFolderWasTakenMeanwhile(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 9);
        $this->updater()->rename($shelf, 'The wrong title');
        $this->addShelf(6, 'Another')->setName('Folder');

        $this->updater()->forgetSeries($shelf);
        $this->assertSame('The wrong title', $shelf->getName());

        $this->updater()->rename($shelf, self::TITLE);
        $this->assertSame(self::TITLE, $shelf->getName(), 'It is not taken for a name an admin wrote');
    }

    public function testTheMatchIsRemoved(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);

        $this->updater()->unmatch($shelf);

        $metadata = $this->metadata[5];
        $this->assertSame([null, true, true], [$shelf->getMangabakaId(), $metadata->isMatchManual(), $metadata->isEmpty()]);
        $this->assertNotNull($metadata->getMatchTried());
        $shelf->setRanobedbId(9);
        $this->updater()->forgetSeries($shelf);
        $this->assertSame([true, true], [$metadata->isMatchManual(), $metadata->getMatchTried() !== null], 'It is not looked for again');
    }

    public function testAMergedSeriesIsStillTheSame(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 7);
        $this->metadataRepository()->findOrNew($shelf)->edit('Mine', [], [], [], null, null);
        $this->answers['/v1/series/7'] = new JsonMockResponse(['data' => ['id' => 7, 'state' => 'merged', 'merged_with' => 84752]]);

        $this->updater()->update($shelf, 7);

        $this->assertSame([84752, 'Mine', false], [$shelf->getMangabakaId(), $this->metadata[5]->getDescription(), $this->metadata[5]->isMatchManual()]);
    }

    public function testNothingChangesWhenMangaBakaDoesNotGiveTheSeries(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 7);
        foreach ([['http_code' => 404], ['http_code' => 500], ['error' => 'Host unreachable']] as $info) {
            $this->answers['/v1/series/7'] = new MockResponse('', $info);
            try {
                $this->updater()->update($shelf, 7, replaceLocked: true, manual: true);
                $this->fail('It must be said.');
            } catch (MetadataException|ExceptionInterface) {
                $this->assertSame([7, 'Folder', []], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata]);
            }
        }
    }

    public function testAShelfThatNobodyKnows(): void
    {
        $shelf = $this->addShelf(5, 'Folder');

        $this->assertTrue($this->updater()->leaveUnmatched($shelf));

        $this->assertSame('Folder', $shelf->getName());
        $this->assertNotNull($this->metadata[5]->getMatchTried());

        $this->saved[] = static fn () => $shelf->setMangabakaId(84752);
        $this->assertFalse($this->updater()->leaveUnmatched($shelf), 'An admin matched it during the search');
        unset($this->shelves[5]);
        $this->assertFalse($this->updater()->leaveUnmatched($shelf));
    }
}
