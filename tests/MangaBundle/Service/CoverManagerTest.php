<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverSource;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\PartKind;
use App\Tests\MangaBundle\MangaFixture;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * The automatic cover of a series and of a part, the ones an admin chooses or sends, and the way back.
 */
class CoverManagerTest extends TestCase
{
    use MetadataTestTrait;

    private const string COVER = 'https://cdn.mangabaka.org/plain/w{width}/series.{format}';
    private const string IMAGE = 'https://cdn.mangabaka.org/plain/w720/';

    public function testTheCoversOfASeries(): void
    {
        $series = $this->matchedSeries();
        $this->answers = ['/v1/series/3397/images' => [self::fixture('images-3397.json')]];
        $manager = $this->coverManager();

        $covers = $manager->all($series);

        $this->assertSame(['/v1/series/3397/images?type=volume&language=en&language=ko&limit=50&page=1'], $this->asked);
        $this->assertSame([
            0 => 'Cover of the series',
            58617 => 'Volume 1',
            58618 => 'Volume 2',
            132 => 'Volume 1 (Korean)',
            133 => 'Volume 2 (Korean)',
        ], array_column($covers, 'label', 'id'));
        $this->assertSame('https://cdn.mangabaka.org/plain/w240/series.jpg', $covers[0]['url']);

        $manager->all($series);
        $this->assertCount(1, $this->asked, 'They are kept while one is chosen');
    }

    public function testTheCoversOfAVolumeStartWithItsOwn(): void
    {
        $series = $this->matchedSeries();
        $this->answers = ['/v1/series/3397/images' => self::fixture('images-3397.json')];

        $this->assertSame([58618, 133, 58617, 132, 0], array_column($this->coverManager()->all($this->addPart(12, $series, 'v02.cbz', PartKind::Volume, 2)), 'id'));
        $this->assertSame([58617, 58618, 132, 133, 0], array_column($this->coverManager()->all($this->addPart(13, $series, 'c002.zip', PartKind::Chapter, 2)), 'id'), 'Not the ones of volume 2');
    }

    public function testASeriesWithoutAMatchHasNone(): void
    {
        $this->assertSame([], $this->coverManager()->all($this->addSeries(5, 'A')));
        $this->assertSame([], $this->asked);
    }

    public function testAChosenCover(): void
    {
        $series = $this->matchedSeries();
        $part = $this->addPart(12, $series, 'v02.cbz', PartKind::Volume, 2);
        $this->answers = ['/v1/series/3397/images' => self::fixture('images-3397.json'), self::IMAGE => self::image()];

        $this->coverManager()->choose($part, 58618);
        $this->coverManager()->choose($series, 0);

        $row = $this->partMetadata[12];
        $this->assertSame([CoverSource::Provider, ['cover']], [$row->getCoverSource(), $row->getLockedFields()]);
        $this->assertSame([CoverSource::Provider, ['cover']], [$this->seriesMetadata[5]->getCoverSource(), $this->seriesMetadata[5]->getLockedFields()]);
        $this->assertSame([$row->getCoverPath(), $this->seriesMetadata[5]->getCoverPath()], $this->storedCovers());
        $this->assertSame(['manga_thumb/' . $row->getCoverPath(), 'manga_thumb/' . $this->seriesMetadata[5]->getCoverPath(), 'manga_cover/' . $this->seriesMetadata[5]->getCoverPath()], $this->warmed, 'Only a series is shown large');
    }

    public function testACoverThatIsNotOneOfTheSeries(): void
    {
        $series = $this->matchedSeries();
        $this->answers = ['/v1/series/3397/images' => self::fixture('images-3397.json')];

        $this->expectException(MetadataException::class);

        $this->coverManager()->choose($series, 99);
    }

    public function testAChosenCoverThatCannotBeDownloadedChangesNothing(): void
    {
        $series = $this->matchedSeries();
        $this->answers = ['/v1/series/3397/images' => self::fixture('images-3397.json'), self::IMAGE => new MockResponse('', ['http_code' => 500])];

        try {
            $this->coverManager()->choose($series, 0);
            $this->fail();
        } catch (ServerExceptionInterface) {
            $this->assertSame([CoverSource::Page, []], [$this->seriesMetadata[5]->getCoverSource(), $this->seriesMetadata[5]->getLockedFields()]);
        }
    }

    public function testALockSavedDuringTheDownloadStays(): void
    {
        $series = $this->matchedSeries();
        $this->answers = ['/v1/series/3397/images' => self::fixture('images-3397.json'), self::IMAGE => self::image()];
        $this->meanwhile[self::IMAGE] = fn () => $this->seriesMetadata[5]->lock('title');

        $this->coverManager()->choose($series, 0);

        $this->assertSame(['title', 'cover'], $this->seriesMetadata[5]->getLockedFields());
    }

    public function testASeriesThatIsDeletedDuringTheDownload(): void
    {
        $series = $this->matchedSeries();
        $this->answers = ['/v1/series/3397/images' => self::fixture('images-3397.json'), self::IMAGE => self::image()];
        $this->meanwhile[self::IMAGE] = function (): void {
            unset($this->series[5]);
        };

        try {
            $this->coverManager()->choose($series, 0);
            $this->fail();
        } catch (MangaException) {
            $this->assertSame([], $this->storedCovers());
        }
    }

    public function testAnUploadedCoverReplacesTheOtherOne(): void
    {
        $series = $this->matchedSeries();
        $manager = $this->coverManager();
        $manager->upload($series, MangaFixture::image('one'));
        $first = $this->seriesMetadata[5]->getCoverPath();

        $manager->upload($series, MangaFixture::image('two'));

        $metadata = $this->seriesMetadata[5];
        $this->assertSame([CoverSource::Upload, true], [$metadata->getCoverSource(), $metadata->isLocked('cover')]);
        $this->assertNotSame($first, $metadata->getCoverPath(), 'The browser must not show the old one');
        $this->assertSame([$metadata->getCoverPath()], $this->storedCovers());
        $this->assertContains($first, $this->forgotten);
    }

    public function testAnUploadThatIsNoImageChangesNothing(): void
    {
        $series = $this->matchedSeries();
        try {
            $this->coverManager()->upload($series, 'text');
            $this->fail();
        } catch (MetadataException) {
            $this->assertSame([CoverSource::Page, []], [$this->seriesMetadata[5]->getCoverSource(), $this->seriesMetadata[5]->getLockedFields()]);
        }
    }

    public function testBackToTheAutomaticCover(): void
    {
        $series = $this->matchedSeries();
        $part = $this->addPart(12, $series, 'v02.cbz', PartKind::Volume, 2);
        $this->answers = [self::IMAGE . 'series' => [self::image()]];
        $manager = $this->coverManager();
        $manager->upload($series, MangaFixture::image('one'));
        $manager->upload($part, MangaFixture::image('one'));

        $manager->reset($series);
        $manager->reset($part);

        $this->assertSame([CoverSource::Provider, []], [$this->seriesMetadata[5]->getCoverSource(), $this->seriesMetadata[5]->getLockedFields()]);
        $this->assertSame([], $this->partMetadata, 'The first page: nothing is left to remember');
        $this->assertSame([$this->seriesMetadata[5]->getCoverPath()], $this->storedCovers());
    }

    public function testTheAutomaticCoverCannotBeDownloaded(): void
    {
        $series = $this->matchedSeries();
        $this->answers = [self::IMAGE => new MockResponse('', ['http_code' => 500])];
        $manager = $this->coverManager();
        $manager->upload($series, MangaFixture::image('one'));

        $manager->reset($series);

        $this->assertSame([CoverSource::Page, null, []], [$this->seriesMetadata[5]->getCoverSource(), $this->seriesMetadata[5]->getCoverPath(), $this->seriesMetadata[5]->getLockedFields()]);
        $this->assertSame([], $this->storedCovers());
    }

    public function testTheCoverOfMangaBakaIsDownloadedOnce(): void
    {
        $this->matchedSeries();
        $this->answers = [self::IMAGE => [self::image()]];
        $manager = $this->coverManager();

        foreach (range(1, 2) as $time) {
            $manager->follow($this->seriesMetadata[5], $manager->download($this->series[5], self::COVER));
        }

        $this->assertCount(1, $this->asked);
        $this->assertCount(1, $this->storedCovers());
    }

    private function matchedSeries(): Series
    {
        $series = $this->addSeries(5, 'Solo Leveling', 3397);
        $this->seriesMetadataRepository()->findOrNew($series)->fill(new MetadataSeries(3397, 'Solo Leveling', type: 'manhwa', cover: self::COVER), $this->clock->now());

        return $series;
    }
}
