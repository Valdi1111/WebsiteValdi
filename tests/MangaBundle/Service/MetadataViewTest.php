<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataStatus;
use App\CoreBundle\Model\Metadata\MetadataVolume;
use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\MangaBundle\Model\Api\PartMetadataInput;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\MetadataEditor;
use App\MangaBundle\Service\MetadataView;
use App\Tests\MangaBundle\MangaFixture;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * What the pages get of the metadata, and what an admin writes in them (MetadataEditor).
 */
class MetadataViewTest extends TestCase
{
    use MetadataTestTrait;

    private const array NOTHING = ['total_chapters' => null, 'total_volumes' => null, 'status' => null, 'cover_url' => null, 'cover_source' => CoverSource::Page];

    public function testAListOfSeries(): void
    {
        $read = $this->addSeries(5, 'A', 1995);
        $this->seriesMetadataRepository()->findOrNew($read)->fill(new MetadataSeries(1995, 'A', status: MetadataStatus::Hiatus, totalChapters: 147, totalVolumes: 15));
        $this->coverManager()->upload($read, MangaFixture::image('a'));
        $plain = $this->addSeries(6, 'B');
        $empty = $this->addSeries(7, 'C');
        $first = [5 => $this->addPart(11, $read, 'v01.cbz')->setContent(1, 16, 255), 6 => $this->addPart(12, $plain, 'v01.cbz')->setContent(1, 16, 255)];

        $this->assertSame([
            5 => ['total_chapters' => 147, 'total_volumes' => 15, 'status' => MetadataStatus::Hiatus, 'cover_url' => '/manga_thumb/' . $this->seriesMetadata[5]->getCoverPath(), 'cover_source' => CoverSource::Upload],
            6 => array_replace(self::NOTHING, ['cover_url' => '/manga_thumb/12?v=ff-10']),
            7 => self::NOTHING,
        ], $this->view()->series([$read, $plain, $empty], $first));
        $this->assertStringStartsWith('/manga_cover/series/5/', $this->view()->series([$read], $first, CoverUrlGenerator::FILTER_COVER)[5]['cover_url']);
    }

    public function testTheDetailOfASeries(): void
    {
        $series = $this->addSeries(5, 'A');
        $this->assertSame(['match' => null, 'metadata' => null], $this->view()->detail($series));

        $this->seriesMetadataRepository()->findOrNew($series)->setMatch(true, $this->clock->now());
        $this->assertNull($this->view()->detail($series)['metadata'], 'Only that an admin wants no match');

        $series->setMangabakaId(1995);
        $this->seriesMetadata[5]->fill(new MetadataSeries(1995, 'A', contentRating: ContentRating::Suggestive, licensed: false, authors: ['B'], rating: 87.1, malId: 126287, anilistId: 118586), $this->clock->now())->lock('title');
        $detail = $this->view()->detail($series);
        $this->assertSame(['mangabaka_id' => 1995, 'url' => 'https://mangabaka.org/1995', 'manual' => true, 'links' => [
            ['name' => 'MyAnimeList', 'url' => 'https://myanimelist.net/manga/126287'],
            ['name' => 'AniList', 'url' => 'https://anilist.co/manga/118586'],
        ]], $detail['match']);
        $this->assertSame([
            'description' => null, 'authors' => ['B'], 'artists' => [], 'genres' => [], 'status' => null, 'year' => null, 'type' => null, 'content_rating' => ContentRating::Suggestive, 'licensed' => false,
            'total_chapters' => null, 'total_volumes' => null, 'rating' => 87.1, 'fetched' => $this->seriesMetadata[5]->getFetched(), 'locked' => ['title'],
        ], $detail['metadata']);
    }

    public function testAListOfParts(): void
    {
        $series = $this->addSeries(5, 'A');
        $volume = $this->addPart(11, $series, 'v01.cbz')->setContent(1, 16, 255)->setLockedFields(['number']);
        $this->partMetadataRepository()->findOrNew($volume)->fill(new MetadataVolume(1, '2021-03-02', 'Text'))->lock('release_date');
        $broken = $this->addPart(12, $series, 'v02.cbz')->setContent(0, 16, 255, 'Broken.');
        $this->coverManager()->upload($broken, MangaFixture::image('a'));
        $plain = $this->addPart(13, $series, 'c001.zip', PartKind::Chapter)->setContent(0, 16, 255, 'Broken.');

        $this->assertSame([
            11 => ['locked' => ['number', 'release_date'], 'release_date' => '2021-03-02', 'has_description' => true, 'cover_url' => '/manga_thumb/11?v=ff-10', 'cover_source' => CoverSource::Page],
            12 => ['locked' => ['cover'], 'release_date' => null, 'has_description' => false, 'cover_url' => '/manga_thumb/' . $this->partMetadata[12]->getCoverPath(), 'cover_source' => CoverSource::Upload],
            13 => ['locked' => [], 'release_date' => null, 'has_description' => false, 'cover_url' => null, 'cover_source' => CoverSource::Page],
        ], $this->view()->parts([$volume, $broken, $plain]));
    }

    public function testAnImageThatIsNotMadeYetHasNoAddress(): void
    {
        $series = $this->addSeries(5, 'A');
        $part = $this->addPart(11, $series, 'v01.cbz')->setContent(1, 16, 255);
        $this->madeFilters = [];

        $this->assertNull($this->view()->parts([$part])[11]['cover_url'], 'The browser would make PHP make it');
        $this->assertNull($this->view()->series([$series], [5 => $part])[5]['cover_url']);
        $this->assertNull($this->view()->series([$series], [5 => $part], CoverUrlGenerator::FILTER_COVER)[5]['cover_url']);

        $this->coverManager()->upload($part, MangaFixture::image('a'));
        $this->assertSame('/manga_thumb/' . $this->partMetadata[11]->getCoverPath(), $this->view()->parts([$part])[11]['cover_url'], 'A cover that is stored is made with it');
    }

    public function testTheSmallCoverStandsInForTheLargeOne(): void
    {
        $series = $this->addSeries(5, 'A');
        $part = $this->addPart(11, $series, 'v01.cbz')->setContent(1, 16, 255);
        $cover = fn (): ?string => $this->view()->series([$series], [5 => $part], CoverUrlGenerator::FILTER_COVER)[5]['cover_url'];
        $this->assertSame('/manga_cover/11?v=ff-10', $cover());

        $this->madeFilters = [CoverUrlGenerator::FILTER_THUMB];
        $this->assertSame('/manga_thumb/11?v=ff-10', $cover(), 'The part has just become the first one of its series');
    }

    public function testAChangedFieldIsLocked(): void
    {
        $series = $this->addSeries(5, 'A', 1995);
        $this->seriesMetadataRepository()->findOrNew($series)->fill(new MetadataSeries(1995, 'A', year: 2020, authors: ['B'], description: 'Text'), $this->clock->now())->lock('title');

        $this->editor()->editSeries($series, new SeriesMetadataInput(' Text ', [' B', 'C', '', 'C'], status: MetadataStatus::Completed, year: 2020));

        $metadata = $this->seriesMetadata[5];
        $this->assertSame([['B', 'C'], MetadataStatus::Completed], [$metadata->getAuthors(), $metadata->getStatus()]);
        $this->assertSame(['title', 'authors', 'status'], $metadata->getLockedFields(), 'Neither the year nor the description changed');
    }

    public function testTheLocksThatAreSentAreTheOnesAfterIt(): void
    {
        $series = $this->addSeries(5, 'A');
        $this->seriesMetadataRepository()->findOrNew($series)->lock('title', 'cover');

        $this->editor()->editSeries($series, new SeriesMetadataInput('Text', locked: ['year', 'cover', 'other']));

        $this->assertSame(['year', 'cover'], $this->seriesMetadata[5]->getLockedFields());
    }

    public function testWhatIsWrittenOfAPart(): void
    {
        $part = $this->addPart(11, $this->addSeries(5, 'A'), 'v01.cbz');
        $nothing = ['description' => null, 'release_date' => null, 'isbn' => null, 'locked' => []];
        $this->assertSame($nothing, $this->view()->part($part));

        $this->editor()->editPart($part, new PartMetadataInput('Text', '2021-03-02'));
        $this->assertSame(['description' => 'Text', 'release_date' => '2021-03-02', 'isbn' => null, 'locked' => ['description', 'release_date']], $this->view()->part($part));

        // The page sends all the locks of the part
        $this->editor()->editPart($part, new PartMetadataInput('Text', '', ['kind', 'description']));
        $this->assertSame(['description' => 'Text', 'release_date' => null, 'isbn' => null, 'locked' => ['description']], $this->view()->part($part));

        $this->editor()->editPart($part, new PartMetadataInput(locked: []));
        $this->assertSame([$nothing, []], [$this->view()->part($part), $this->partMetadata]);
    }

    private function view(): MetadataView
    {
        return new MetadataView($this->seriesMetadataRepository(), $this->partMetadataRepository(), new CoverUrlGenerator($this->cacheManager()));
    }

    private function editor(): MetadataEditor
    {
        return new MetadataEditor($this->seriesMetadataRepository(), $this->partMetadataRepository(), $this->metadataEntityManager());
    }
}
