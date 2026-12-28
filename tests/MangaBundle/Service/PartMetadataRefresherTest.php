<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\PartFinder;
use App\MangaBundle\Service\PartMetadataRefresher;
use App\Tests\MangaBundle\MangaFixture;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

/**
 * Some parts read again from their files, then from MangaBaka by their number.
 */
class PartMetadataRefresherTest extends TestCase
{
    use MetadataTestTrait;

    public function testAVolumeAndAChapter(): void
    {
        $series = $this->addSeries(5, 'A', 3397);
        $volume = $this->part(11, $series, 'v02.cbz', 3, PartKind::Chapter, 9);
        $chapter = $this->part(12, $series, 'c012.zip', 2, PartKind::Volume, 1);

        $this->assertSame([], $this->refresher()->refresh($series, [$volume, $chapter], false));

        $this->assertSame([PartKind::Volume, 2.0, 3, 1], [$volume->getKind(), $volume->getNumber(), $volume->getPageCount(), $volume->getPosition()]);
        $this->assertSame([PartKind::Chapter, 12.0, 2, 2], [$chapter->getKind(), $chapter->getNumber(), $chapter->getPageCount(), $chapter->getPosition()]);
        $this->assertSame(filesize($this->fixture->root . '/A/v02.cbz'), $volume->getSize(), 'The next scan does not read it again');
        $this->assertSame(filemtime($this->fixture->root . '/A/v02.cbz'), $volume->getModified());
        $this->assertSame(['11', '12'], $this->forgotten, 'Their first pages');
        $this->assertSame([11], array_keys($this->partMetadata));
        $this->assertSame('2021-07-20', $this->partMetadata[11]->getReleaseDate(), 'By the number that was just read');
    }

    public function testTheLockedKindAndNumberStay(): void
    {
        $series = $this->addSeries(5, 'A');
        $part = $this->part(11, $series, 'v02.cbz', 1, PartKind::Chapter, 9)->setLockedFields(['kind', 'number']);

        $this->refresher()->refresh($series, [$part], false);
        $this->assertSame([PartKind::Chapter, 9.0], [$part->getKind(), $part->getNumber()]);

        $this->refresher()->refresh($series, [$part], true);
        $this->assertSame([PartKind::Volume, 2.0, []], [$part->getKind(), $part->getNumber(), $part->getLockedFields()]);
    }

    public function testAChapterGetsItsFirstPageBack(): void
    {
        $series = $this->addSeries(5, 'A');
        $part = $this->part(11, $series, 'c001.zip', 1, PartKind::Chapter, 1);
        $this->coverManager()->upload($part, MangaFixture::image('mine'));

        $this->refresher()->refresh($series, [$part], false);
        $this->assertCount(1, $this->storedCovers(), 'It is locked');

        $this->refresher()->refresh($series, [$part], true);
        $this->assertSame([[], []], [$this->storedCovers(), $this->partMetadata]);
        $this->assertSame([], $this->asked, 'The series has no match');
    }

    public function testWhatIsNotThereStaysAsItWas(): void
    {
        $series = $this->addSeries(5, 'A');
        $this->fixture->file('A/v02.cbz', 'broken');
        $gone = $this->addPart(11, $series, 'v01.cbz', PartKind::Volume, 7)->setContent(40, 100, 1);
        $broken = $this->addPart(12, $series, 'v02.cbz', PartKind::Volume, 2)->setContent(40, 100, 1);

        $errors = $this->refresher()->refresh($series, [$gone, $broken], false);

        $this->assertSame(['v01.cbz'], array_keys($errors));
        $this->assertSame([40, 7.0], [$gone->getPageCount(), $gone->getNumber()]);
        $this->assertSame([0, 'The file is not a readable zip archive.'], [$broken->getPageCount(), $broken->getError()]);
    }

    public function testACorrectionWhileTheFilesAreRead(): void
    {
        $series = $this->addSeries(5, 'A');
        $part = $this->part(11, $series, 'v02.cbz', 3, PartKind::Volume, 2);
        $deleted = $this->part(12, $series, 'v03.cbz', 3, PartKind::Volume, 9);
        $this->saved[] = static fn (): Part => $part->setNumber(7)->setLockedFields(['number']);
        $this->saved[] = function (): void {
            unset($this->parts[12]);
        };

        $this->refresher()->refresh($series, [$part, $deleted], false);

        $this->assertSame([7.0, 3], [$part->getNumber(), $part->getPageCount()]);
        $this->assertSame([9.0, 0], [$deleted->getNumber(), $deleted->getPageCount()]);
    }

    public function testADescriptionWhileMangaBakaAnswers(): void
    {
        $series = $this->addSeries(5, 'A', 3397);
        $part = $this->part(11, $series, 'v02.cbz', 3, PartKind::Volume, 2);
        $other = $this->part(12, $series, 'v01.cbz', 3, PartKind::Volume, 1);
        $refresher = $this->refresher();
        $this->meanwhile['/v1/series/3397/works'] = fn () => $this->partMetadataRepository()->findOrNew($part)->edit('Mine', null);

        $refresher->refresh($series, [$part, $other], false);

        $this->assertSame(['Mine', '2021-07-20', ['description']], [$this->partMetadata[11]->getDescription(), $this->partMetadata[11]->getReleaseDate(), $this->partMetadata[11]->getLockedFields()]);
        $this->assertStringStartsWith('Known as', $this->partMetadata[12]->getDescription());
    }

    public function testAnotherMatchWhileMangaBakaAnswers(): void
    {
        $series = $this->addSeries(5, 'A', 3397);
        $part = $this->part(11, $series, 'v02.cbz', 3, PartKind::Volume, 2);
        $refresher = $this->refresher();
        $this->meanwhile['/v1/series/3397/works'] = static fn (): Series => $series->setMangabakaId(1995);

        $refresher->refresh($series, [$part], false);

        $this->assertSame([1995, null, []], [$series->getMangabakaId(), $series->getReleases(), $this->partMetadata]);
    }

    public function testALibraryThatIsNotThere(): void
    {
        $series = $this->addSeries(5, 'A');
        $part = $this->part(11, $series, 'v01.cbz', 1, PartKind::Volume, 7);
        $this->fixture->remove('');

        $this->assertStringContainsString('its disk may not be mounted', $this->refresher()->refresh($series, [$part], true)['v01.cbz']);
        $this->assertSame(7.0, $part->getNumber());
    }

    public function testAnErrorOfMangaBakaKeepsWhatTheFileSays(): void
    {
        $series = $this->addSeries(5, 'A', 3397);
        $part = $this->part(11, $series, 'v02.cbz', 3, PartKind::Volume, 9);
        $refresher = $this->refresher();
        $this->answers = ['/v1/series/3397/works' => new MockResponse('', ['http_code' => 500])];

        try {
            $refresher->refresh($series, [$part], false);
            $this->fail();
        } catch (ServerExceptionInterface) {
            $this->assertSame([3, 2.0], [$part->getPageCount(), $part->getNumber()]);
        }
    }

    private function part(int $id, Series $series, string $path, int $pages, PartKind $kind, float $number): Part
    {
        $this->fixture->archive('A/' . $path, array_map(static fn (int $page): string => "$page.jpg", range(1, $pages)));

        return $this->addPart($id, $series, $path, $kind, $number);
    }

    private function refresher(): PartMetadataRefresher
    {
        $this->answers = ['/v1/series/3397/works' => self::fixture('works-3397.json')];

        return new PartMetadataRefresher(new MangaFolder(), new PartFinder(), $this->partRepository(), $this->seriesMetadataRepository(), new PartCache($this->cacheManager(), new ArrayAdapter(), $this->coverStore()), $this->updater(), $this->metadataEntityManager());
    }
}
