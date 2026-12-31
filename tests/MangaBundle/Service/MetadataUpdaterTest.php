<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\PartKind;
use App\Tests\MangaBundle\MangaFixture;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * What MangaBaka changes in a series and in its volumes, what the locks keep, and a match that changes.
 */
class MetadataUpdaterTest extends TestCase
{
    use MetadataTestTrait;

    private const string TITLE = "Frieren: Beyond Journey's End";

    /**
     * @return iterable<string, array{string}> the request during which the admin saves
     */
    public static function requests(): iterable
    {
        yield 'the first one' => ['/v1/series/1995'];
        yield 'the volumes' => ['/v1/series/1995/works'];
        yield 'the cover, which is the last one' => ['https://cdn'];
    }

    #[DataProvider('requests')]
    public function testAnEditDuringARequestStays(string $request): void
    {
        $series = $this->frieren(1995);
        $part = $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->updater()->update($series, 1995);
        $this->answers['https://cdn'] = self::image();
        array_map(unlink(...), glob($this->fixture->root . '/covers/series/5/*') ?: []);
        $this->meanwhile[$request] = function () use ($series, $part): void {
            $series->setTitle('My title');
            $this->seriesMetadata[5]->lock('title')->edit('Mine', [], [], [], null, 1999)->unlock('year');
            $this->partMetadata[11]->edit('Mine too', '2021-03-02');
            $this->coverStore()->write('series/5/0123456789abcdef', 'uploaded');
            $this->seriesMetadata[5]->lock('cover')->setCover(CoverSource::Upload, '0123456789abcdef');
            $part->setNumber(2);
        };

        $this->updater()->update($series, 1995);

        $metadata = $this->seriesMetadata[5];
        $this->assertSame([], $this->meanwhile, 'It was asked');
        $this->assertSame(['My title', 'Mine', 2020], [$series->getTitle(), $metadata->getDescription(), $metadata->getYear()], 'The year is not locked');
        $this->assertSame([CoverSource::Upload, ['series/5/0123456789abcdef']], [$metadata->getCoverSource(), $this->storedCovers()]);
        $this->assertSame(['Mine too', '2021-07-20'], [$this->partMetadata[11]->getDescription(), $this->partMetadata[11]->getReleaseDate()], 'The date of the number it has now');
    }

    public function testAMatchThatChangesDuringARequestStays(): void
    {
        $series = $this->frieren(1995);
        $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->meanwhile['https://cdn'] = static fn (): Series => $series->setMangabakaId(3397);

        $this->assertTrue($this->updater()->update($series, 1995));

        $this->assertSame([3397, 'Frieren', null], [$series->getMangabakaId(), $series->getTitle(), $series->getReleases()]);
        $this->assertSame([[], [], []], [$this->seriesMetadata, $this->partMetadata, $this->storedCovers()]);
    }

    public function testAnAutomaticMatchThatAnAdminRefusesMeanwhile(): void
    {
        $series = $this->frieren();
        $this->meanwhile['/v1/series/1995'] = fn () => $this->seriesMetadataRepository()->findOrNew($series)->setMatch(true, $this->clock->now());

        $this->updater()->update($series, 1995);

        $this->assertSame([null, null], [$series->getMangabakaId(), $this->seriesMetadata[5]->getFetched()]);
    }

    public function testTheMatchOfAnAdminCountsMoreThanAnotherOne(): void
    {
        $series = $this->frieren();
        $this->meanwhile['/v1/series/1995'] = static fn (): Series => $series->setMangabakaId(3397);

        $this->updater()->update($series, 1995, manual: true);

        $this->assertSame([1995, true], [$series->getMangabakaId(), $this->seriesMetadata[5]->isMatchManual()]);
    }

    public function testASeriesThatIsDeletedMeanwhile(): void
    {
        $series = $this->frieren(1995);
        $this->meanwhile['https://cdn'] = function (): void {
            unset($this->series[5]);
        };

        $this->assertTrue($this->updater()->update($series, 1995));
        $this->assertSame([[], []], [$this->seriesMetadata, $this->storedCovers()]);

        $this->expectException(MangaException::class);
        $this->updater()->update($series, 1995, manual: true);
    }

    public function testANewMatch(): void
    {
        $series = $this->frieren();
        $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->addPart(12, $series, 'v03.cbz', PartKind::Volume, 3);
        $this->addPart(13, $series, 'c001.zip', PartKind::Chapter, 1);

        $this->assertTrue($this->updater()->update($series, 1995));

        $this->assertSame([1995, self::TITLE], [$series->getMangabakaId(), $series->getTitle()]);
        $metadata = $this->seriesMetadata[5];
        $this->assertSame([MetadataStatus::Hiatus, 2020, 147, 15], [$metadata->getStatus(), $metadata->getYear(), $metadata->getTotalChapters(), $metadata->getTotalVolumes()]);
        $this->assertSame([false, CoverSource::Provider, []], [$metadata->isMatchManual(), $metadata->getCoverSource(), $metadata->getLockedFields()]);
        $this->assertEquals($this->clock->now(), $metadata->getMatchTried());
        $this->assertSame([$metadata->getCoverPath()], $this->storedCovers());

        $this->assertSame([11], array_keys($this->partMetadata), 'MangaBaka has no volume 3, and nothing on the chapters');
        $this->assertSame(['2021-03-02', '9781975319434'], [$this->partMetadata[11]->getReleaseDate(), $this->partMetadata[11]->getIsbn()]);
        $this->assertSame([['number' => 1.0, 'date' => '2021-03-02'], ['number' => 2.0, 'date' => '2021-07-20']], $series->getReleases(), 'The check for new volumes has nothing more to ask');
    }

    public function testTheVolumesOfASeriesOfChaptersAreNotAsked(): void
    {
        $series = $this->frieren();
        $this->addPart(13, $series, 'c001.zip', PartKind::Chapter, 1);

        $this->updater()->update($series, 1995);

        $this->assertSame(['/v1/series/1995'], array_values(array_filter($this->asked, static fn (string $path): bool => str_starts_with($path, '/v1'))));
        $this->assertNull($series->getReleasesChecked());
    }

    /**
     * @return iterable<string, array{string, bool, string}> the title of the series, whether it is locked, the one after
     */
    public static function titles(): iterable
    {
        yield 'the one of the folder' => ['Frieren', false, self::TITLE];
        yield 'the last one of MangaBaka' => ['Old title', false, self::TITLE];
        yield 'another one' => ['My title', false, 'My title'];
        yield 'the one of the folder, locked' => ['Frieren', true, 'Frieren'];
    }

    #[DataProvider('titles')]
    public function testTheTitle(string $title, bool $locked, string $expected): void
    {
        $series = $this->frieren(1995)->setTitle($title);
        $metadata = $this->seriesMetadataRepository()->findOrNew($series);
        new \ReflectionProperty($metadata, 'providerTitle')->setValue($metadata, 'Old title');
        $metadata->setLockedFields($locked ? ['title'] : []);

        $this->updater()->update($series, 1995);

        $this->assertSame($expected, $series->getTitle());
    }

    public function testTheLockedFieldsStay(): void
    {
        $series = $this->frieren(1995);
        $part = $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->seriesMetadataRepository()->findOrNew($series)->edit('Mine', ['Me'], [], [], MetadataStatus::Completed, 1999)->unlock('year');
        $this->partMetadataRepository()->findOrNew($part)->edit('Mine too', null);
        $this->coverManager()->upload($series, MangaFixture::image('mine'));

        $this->updater()->update($series, 1995);

        $metadata = $this->seriesMetadata[5];
        $this->assertSame(['Mine', ['Me'], MetadataStatus::Completed], [$metadata->getDescription(), $metadata->getAuthors(), $metadata->getStatus()]);
        $this->assertSame([2020, ['Tsukasa Abe'], 147, ContentRating::Safe, true], [$metadata->getYear(), $metadata->getArtists(), $metadata->getTotalChapters(), $metadata->getContentRating(), $metadata->isLicensed()], 'The other ones are read');
        $this->assertSame([CoverSource::Upload, ['description', 'authors', 'status', 'cover']], [$metadata->getCoverSource(), $metadata->getLockedFields()]);
        $this->assertSame(['Mine too', '2021-03-02'], [$this->partMetadata[11]->getDescription(), $this->partMetadata[11]->getReleaseDate()]);
    }

    public function testTheLockedFieldsAreReplaced(): void
    {
        $series = $this->frieren(1995)->setTitle('My title');
        $volume = $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $chapter = $this->addPart(12, $series, 'c001.zip', PartKind::Chapter, 1);
        $this->seriesMetadataRepository()->findOrNew($series)->edit('Mine', [], [], [], null, null)->lock('title');
        $this->partMetadataRepository()->findOrNew($volume)->edit('Mine too', null);
        $this->partMetadataRepository()->findOrNew($chapter)->edit('Only mine', null);
        foreach ([$series, $volume] as $owner) {
            $this->coverManager()->upload($owner, MangaFixture::image('mine'));
        }

        $this->updater()->update($series, 1995, true);

        $metadata = $this->seriesMetadata[5];
        $this->assertSame([self::TITLE, CoverSource::Provider, []], [$series->getTitle(), $metadata->getCoverSource(), $metadata->getLockedFields()]);
        $this->assertStringStartsWith('The adventure is over', $metadata->getDescription());
        $this->assertStringStartsWith('Known as', $this->partMetadata[11]->getDescription());
        $this->assertSame([CoverSource::Page, []], [$this->partMetadata[11]->getCoverSource(), $this->partMetadata[11]->getLockedFields()]);
        $this->assertSame(['Only mine', ['description']], [$this->partMetadata[12]->getDescription(), $this->partMetadata[12]->getLockedFields()], 'MangaBaka has nothing to put in its place');
        $this->assertSame([$metadata->getCoverPath()], $this->storedCovers());
    }

    public function testAnotherMatchDropsWhatCameFromTheOldOne(): void
    {
        $series = $this->addSeries(5, 'Frieren', 3397)->setTitle('Solo Leveling')->setReleases(3397, [['number' => 9.0, 'date' => '2020-01-01']], $this->clock->now());
        $volume = $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $other = $this->addPart(12, $series, 'v09.cbz', PartKind::Volume, 9);
        $this->answers = [
            '/v1/series/3397/images' => self::fixture('images-3397.json'),
            '/v1/series/3397' => new JsonMockResponse(['data' => ['id' => 3397, 'state' => 'active', 'title' => 'Solo Leveling', 'type' => 'manhwa', 'description' => 'Hunters', 'authors' => ['Chu-Gong']]]),
            '/v1/series/1995/works' => new JsonMockResponse(['data' => [], 'pagination' => ['next' => null]]),
            '/v1/series/1995' => self::fixture('series-1995.json'),
            '/v1/series/3397/works' => self::fixture('works-3397.json'),
            'https://cdn' => self::image(),
        ];
        $this->updater()->update($series, 3397);
        $this->seriesMetadata[5]->lock('authors');
        $this->coverManager()->choose($volume, 58617);
        $this->coverManager()->upload($other, MangaFixture::image('mine'));

        $this->updater()->update($series, 1995, manual: true);

        $metadata = $this->seriesMetadata[5];
        $this->assertSame([1995, self::TITLE, []], [$series->getMangabakaId(), $series->getTitle(), $series->getReleases()]);
        $this->assertSame([true, ['Chu-Gong'], ['authors']], [$metadata->isMatchManual(), $metadata->getAuthors(), $metadata->getLockedFields()]);
        $this->assertSame([12], array_keys($this->partMetadata), 'The text, the date and the cover of the wrong volume are gone');
        $this->assertSame([$this->partMetadata[12]->getCoverPath(), $metadata->getCoverPath()], $this->storedCovers());
    }

    public function testTheMatchIsRemoved(): void
    {
        $series = $this->frieren();
        $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->updater()->update($series, 1995);

        $this->updater()->unmatch($series);

        $metadata = $this->seriesMetadata[5];
        $this->assertSame([null, 'Frieren', null, null], [$series->getMangabakaId(), $series->getTitle(), $series->getReleases(), $series->getReleasesChecked()]);
        $this->assertSame([true, true, CoverSource::Page], [$metadata->isMatchManual(), $metadata->isEmpty(), $metadata->getCoverSource()]);
        $this->assertSame([[], []], [$this->partMetadata, $this->storedCovers()]);
    }

    public function testAMergedSeriesIsStillTheSame(): void
    {
        $series = $this->frieren(7);
        $this->seriesMetadataRepository()->findOrNew($series)->edit('Mine', [], [], [], null, null);
        $this->coverManager()->upload($series, MangaFixture::image('mine'));
        $this->answers['/v1/series/7'] = new JsonMockResponse(['data' => ['id' => 7, 'state' => 'merged', 'merged_with' => 1995]]);

        $this->updater()->update($series, 7);

        $this->assertSame([1995, 'Mine', CoverSource::Upload], [$series->getMangabakaId(), $this->seriesMetadata[5]->getDescription(), $this->seriesMetadata[5]->getCoverSource()]);
    }

    /**
     * @return iterable<string, array{string, MockResponse}> what is asked, the answer
     */
    public static function errors(): iterable
    {
        yield 'on the series' => ['/v1/series/1995', new MockResponse('', ['http_code' => 500])];
        yield 'on the volumes' => ['/v1/series/1995/works', new MockResponse('', ['http_code' => 500])];
        yield 'another shape' => ['/v1/series/1995/works', new JsonMockResponse(['data' => [['number' => 1]], 'pagination' => ['next' => null]])];
        yield 'a series that is not there' => ['/v1/series/1995', new MockResponse('', ['http_code' => 404])];
    }

    #[DataProvider('errors')]
    public function testAnErrorChangesNothing(string $path, MockResponse $answer): void
    {
        $series = $this->addSeries(5, 'Frieren', 3397);
        $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->seriesMetadataRepository()->findOrNew($series)->edit('Old', [], [], [], null, null)->unlock('description');
        $this->answers = ['/v1/series/1995/works' => self::fixture('works-3397.json'), '/v1/series/1995' => self::fixture('series-1995.json')];
        $this->answers[$path] = $answer;

        try {
            $this->updater()->update($series, 1995);
            $this->fail();
        } catch (ExceptionInterface|\UnexpectedValueException|MetadataException) {
            $this->assertSame([3397, 'Frieren', 'Old'], [$series->getMangabakaId(), $series->getTitle(), $this->seriesMetadata[5]->getDescription()]);
        }
    }

    public function testACoverThatCannotBeDownloadedDoesNotStopTheRest(): void
    {
        $series = $this->frieren();
        $this->answers['https://cdn'] = new MockResponse('', ['error' => 'Host unreachable']);

        $this->assertFalse($this->updater()->update($series, 1995));

        $this->assertSame([2020, CoverSource::Page], [$this->seriesMetadata[5]->getYear(), $this->seriesMetadata[5]->getCoverSource()]);
    }

    public function testACoverThatCannotBeStoredDoesNotStopTheRest(): void
    {
        $series = $this->frieren();
        // A file where the folder should be
        $this->fixture->file('covers', '');

        $this->assertFalse($this->updater()->update($series, 1995));

        $this->assertSame([2020, CoverSource::Page], [$this->seriesMetadata[5]->getYear(), $this->seriesMetadata[5]->getCoverSource()]);
    }

    public function testMangaBakaHasNoVolumeAnyMore(): void
    {
        $series = $this->frieren();
        $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 1);
        $this->updater()->update($series, 1995);
        $releases = $series->getReleases();
        $this->answers['/v1/series/1995/works'] = new JsonMockResponse(['data' => [], 'pagination' => ['next' => null]]);

        $this->updater()->update($series, 1995);

        $this->assertSame([$releases, '2021-03-02'], [$series->getReleases(), $this->partMetadata[11]->getReleaseDate()], 'Its data changed in a way the site does not see');
    }

    public function testAVolumeThatIsAChapterLosesWhatItHad(): void
    {
        $series = $this->frieren();
        $part = $this->addPart(11, $series, '001.cbz', PartKind::Volume, 1);
        $this->updater()->update($series, 1995);

        $part->setKind(PartKind::Chapter);
        $this->updater()->update($series, 1995);

        $this->assertSame([], $this->partMetadata);
    }

    /**
     * A series in the folder "Frieren", with the volumes of another one: the fixtures are small.
     */
    private function frieren(?int $mangabakaId = null): Series
    {
        $this->answers = [
            '/v1/series/1995/works' => self::fixture('works-3397.json'),
            '/v1/series/1995' => self::fixture('series-1995.json'),
            'https://cdn' => self::image(),
        ];

        return $this->addSeries(5, 'Frieren', $mangabakaId);
    }
}
