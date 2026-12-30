<?php

namespace App\Tests\BooksBundle\Service\Metadata;

use App\BooksBundle\Model\RanobeDbSeries;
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
 * What MangaBaka and RanobeDB change in a shelf, what the locks keep, and a match that changes.
 */
class ShelfMetadataUpdaterTest extends TestCase
{
    use ShelfMetadataTestTrait;

    private const string TITLE = 'Spice & Wolf';

    public function testANewMatch(): void
    {
        $shelf = $this->addShelf(5, 'Spice Wolf')->setReleases([['title' => 'Vol. 1', 'date' => 20091215]]);

        $this->updater()->update($shelf, 84752);

        $metadata = $this->metadata[5];
        $this->assertSame([84752, self::TITLE, self::TITLE], [$shelf->getMangabakaId(), $shelf->getName(), $metadata->getProviderTitle()]);
        $this->assertSame([MetadataStatus::Releasing, 2006, 'novel', 24, 87.0], [$metadata->getStatus(), $metadata->getYear(), $metadata->getType(), $metadata->getTotalVolumes(), $metadata->getRating()]);
        $this->assertSame([['Isuna Hasekura'], ['Juu Ayakura'], ['Fantasy', 'Supernatural']], [$metadata->getAuthors(), $metadata->getArtists(), $metadata->getGenres()]);
        $this->assertStringStartsWith('The life of a traveling merchant', (string) $metadata->getDescription());
        $this->assertStringStartsWith('https://cdn.mangabaka.org/', (string) $metadata->getProviderCover());
        $this->assertEquals([$this->clock->now(), $this->clock->now()], [$metadata->getFetched(), $metadata->getMatchTried()]);
        $this->assertSame([false, []], [$metadata->isMatchManual(), $metadata->getLockedFields()]);
        $this->assertCount(1, $shelf->getReleases(), 'They are the ones of RanobeDB');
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
    public function testTheTitleOfRanobeDbCountsMoreThanTheOneOfMangaBaka(string $name, string $last, string $expected): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752, 677)->setName($name);
        $this->metadataRepository()->findOrNew($shelf)->setProviderTitle($last);

        $this->updater()->update($shelf, 84752, self::ranobeDb());

        $this->assertSame([$expected, 'Spice and Wolf'], [$shelf->getName(), $this->metadata[5]->getProviderTitle()]);
        $this->assertStringStartsWith('The life of', (string) $this->metadata[5]->getDescription(), 'Only the title');
    }

    public function testTheTitleOfRanobeDbStaysWithoutAMatch(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 677);
        $this->updater()->update($shelf, 84752, self::ranobeDb());

        $this->updater()->unmatch($shelf, self::ranobeDb());

        $metadata = $this->metadata[5];
        $this->assertSame([null, 'Spice and Wolf', 'Spice and Wolf', null], [$shelf->getMangabakaId(), $shelf->getName(), $metadata->getProviderTitle(), $metadata->getDescription()]);

        $this->updater()->unmatch($shelf);

        $this->assertSame('Folder', $shelf->getName(), 'RanobeDB does not answer: the next refresh gives the title back');
    }

    public function testANameFromBeforeTheLocksThatIsAlsoTheTitle(): void
    {
        $shelf = $this->addShelf(5, 'Folder')->setName('Spice and Wolf');

        $this->updater()->update($shelf, 84752, self::ranobeDb());
        $this->updater()->unmatch($shelf);

        $this->assertSame('Spice and Wolf', $shelf->getName(), 'It did not come from the match');

        $this->metadata[5]->lock('title');
        $this->updater()->update($shelf, 84752, self::ranobeDb(), manual: true);
        $this->metadata[5]->unlock('title');
        $this->updater()->update($shelf, 84752);

        $this->assertSame(self::TITLE, $shelf->getName(), 'Without its lock it follows the title');
    }

    public function testALockedNameStays(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->metadataRepository()->findOrNew($shelf)->lock('title');

        $this->updater()->update($shelf, 84752);

        $this->assertSame('Folder', $shelf->getName());
    }

    public function testANameThatAnotherShelfHas(): void
    {
        $shelf = $this->addShelf(5, 'Folder', 84752)->setName('Old title');
        $this->metadataRepository()->findOrNew($shelf)->setProviderTitle('Old title');
        $other = $this->addShelf(6, 'spice & wolf');

        $this->updater()->update($shelf, 84752, replaceLocked: true);

        $this->assertSame(['Old title', 2006], [$shelf->getName(), $this->metadata[5]->getYear()], 'The rest is saved');

        $other->setName('Another');
        $this->updater()->update($shelf, 84752);

        $this->assertSame(self::TITLE, $shelf->getName(), 'It still follows the title');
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
        $shelf = $this->addShelf(5, 'Folder', 84752)->setName('My name');
        $this->metadataRepository()->findOrNew($shelf)->edit('Mine', [], [], [], null, null)->lock('title');

        $this->updater()->update($shelf, 84752, replaceLocked: true);

        $this->assertSame([self::TITLE, []], [$shelf->getName(), $this->metadata[5]->getLockedFields()]);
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
            $this->updater()->forgetMatch($shelf);
            $shelf->setRanobedbId(9);
        };

        $this->updater()->update($shelf, 84752, self::ranobeDb());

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
        $this->assertSame([85198, 'Wolf & Parchment', true], [$shelf->getMangabakaId(), $shelf->getName(), $metadata->isMatchManual()]);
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

    public function testTheFirstSeriesOnRanobeDbKeepsAMatchByName(): void
    {
        $this->answers['https://cdn'] = self::image();
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);
        $this->coverManager()->choose($shelf, 0);
        $cover = $this->storedCovers();
        $this->assertCount(1, $cover);

        $this->updater()->forgetMatch($shelf);
        $shelf->setRanobedbId(677);
        $this->assertSame([84752, self::TITLE, 2006], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata[5]->getYear()], 'It cannot come from another series there');
        $this->updater()->update($shelf, 84752, self::ranobeDb());

        $this->assertSame([84752, 'Spice and Wolf', false], [$shelf->getMangabakaId(), $shelf->getName(), $this->metadata[5]->isMatchManual()]);
        $this->assertSame([CoverSource::Provider, ['cover'], $cover], [$this->metadata[5]->getCoverSource(), $this->metadata[5]->getLockedFields(), $this->storedCovers()]);
    }

    public function testTheMatchIsRemoved(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);

        $this->updater()->unmatch($shelf);

        $metadata = $this->metadata[5];
        $this->assertSame([null, 'Folder', null], [$shelf->getMangabakaId(), $shelf->getName(), $metadata->getProviderTitle()]);
        $this->assertSame([true, true], [$metadata->isMatchManual(), $metadata->isEmpty()]);
        $this->assertNotNull($metadata->getMatchTried());
        $this->updater()->forgetMatch($shelf);
        $this->assertSame([true, true], [$metadata->isMatchManual(), $metadata->getMatchTried() !== null], 'It is not looked for again');
    }

    public function testTheNameOfTheFolderWasTakenMeanwhile(): void
    {
        $shelf = $this->addShelf(5, 'Folder');
        $this->updater()->update($shelf, 84752);
        $this->addShelf(6, 'Another')->setName('Folder');

        $this->updater()->unmatch($shelf);
        $this->assertSame(self::TITLE, $shelf->getName());

        $this->updater()->update($shelf, 85198, manual: true);
        $this->assertSame('Wolf & Parchment: New Theory Spice & Wolf', $shelf->getName(), 'It is not taken for a name an admin wrote');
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

    public function testAShelfThatOnlyRanobeDbKnows(): void
    {
        $shelf = $this->addShelf(5, 'Folder', ranobedbId: 677);

        $this->assertTrue($this->updater()->leaveUnmatched($shelf, self::ranobeDb()));

        $metadata = $this->metadata[5];
        $this->assertSame(['Spice and Wolf', 'Spice and Wolf', null], [$shelf->getName(), $metadata->getProviderTitle(), $metadata->getDescription()]);
        $this->assertEquals([false, $this->clock->now()], [$metadata->isMatchManual(), $metadata->getMatchTried()]);

        $shelf->setName('My name');
        $metadata->lock('title', 'year');
        $this->updater()->leaveUnmatched($shelf, self::ranobeDb());
        $this->assertSame('My name', $shelf->getName());
        $this->updater()->leaveUnmatched($shelf, self::ranobeDb(), true);
        $this->assertSame(['Spice and Wolf', ['year']], [$shelf->getName(), $metadata->getLockedFields()], 'Nothing takes the place of the year');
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

    private static function ranobeDb(): RanobeDbSeries
    {
        return new RanobeDbSeries(677, 'Spice and Wolf', ['Spice and Wolf'], 39115, []);
    }
}
