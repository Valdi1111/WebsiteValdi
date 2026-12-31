<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartOrder;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\Release\NewVolumeFinder;
use App\MangaBundle\Service\SeriesView;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Where a user goes on reading a series, and the volumes that came out after its last one.
 */
class SeriesViewTest extends TestCase
{
    use MangaDatabaseTrait;

    private Series $manga;
    private User $user;

    protected function setUp(): void
    {
        $this->user = new User();
        $this->save($this->manga = new Series($this->library(), 'Manga'));
        for ($number = 1; $number <= 4; ++$number) {
            $this->save($part = new Part($this->manga, "Chapter $number.zip", PartType::Archive));
            $part->setNumber($number)->setPosition($number);
        }
    }

    public function testTheFirstPartWhenNothingWasRead(): void
    {
        $this->assertSame(['part_id' => 2, 'label' => 'Chapter 1', 'page' => 1], $this->toContinue());
    }

    public function testThePartReadLast(): void
    {
        $this->read(1, 9, false, '-2 days');
        $this->read(3, 5, false, '-1 day');

        $this->assertSame(['part_id' => 4, 'label' => 'Chapter 3', 'page' => 5], $this->toContinue());
    }

    public function testTheNextOneWhenItIsFinished(): void
    {
        $this->read(1, 20, true, '-1 day');
        $this->read(3, 7, false, '-9 days');

        $this->assertSame(['part_id' => 3, 'label' => 'Chapter 2', 'page' => 1], $this->toContinue());

        $this->parts[3]->setContent(0, 0, 0, 'Broken');
        $this->assertSame(['part_id' => 4, 'label' => 'Chapter 3', 'page' => 7], $this->toContinue(), 'A part that cannot be read is left out');
    }

    public function testAfterThePartsMarkedAsReadTogether(): void
    {
        foreach ([3, 1, 2] as $number) {
            $this->read($number, 1, true, '-1 day');
        }

        $this->assertSame('Chapter 4', $this->toContinue()['label']);
    }

    public function testTheFirstOneLeftWhenTheLastPartIsFinished(): void
    {
        $this->read(4, 20, true, '-1 day');
        $this->read(1, 20, true, '-2 days');

        $this->assertSame(['part_id' => 3, 'label' => 'Chapter 2', 'page' => 1], $this->toContinue());
    }

    public function testNothingLeft(): void
    {
        foreach ([1, 2, 4] as $number) {
            $this->read($number, 20, true, '-1 day');
        }
        $this->parts[4]->setContent(0, 0, 0, 'Broken');

        $this->assertNull($this->toContinue());
    }

    public function testAPartLeftOutOfTheCount(): void
    {
        $this->parts[4]->setCounted(false);
        $this->read(2, 20, true, '-1 day');
        $this->assertSame('Chapter 3', $this->toContinue()['label'], 'It keeps its place in the reading');
        $this->assertSame([true, true, false, true], array_column($this->view()->detail($this->user, $this->manga)['parts'], 'counted'));

        $this->read(1, 20, true, '-2 days');
        $this->read(4, 20, true, '-1 hour');
        $this->assertNull($this->toContinue(), 'Everything that counts is read');
    }

    public function testTheListHasItForTheSeriesBegun(): void
    {
        $this->read(2, 7, false, '-1 day');
        $this->save($other = new Series($this->library(), 'Other'));
        $this->save(new Part($other, 'Chapter 1.zip', PartType::Archive)->setNumber(1)->setPosition(1));

        $this->assertSame(
            ['Other' => null, 'Manga' => ['part_id' => 3, 'label' => 'Chapter 2', 'page' => 7]],
            array_column($this->view(['lastRead' => '2026-12-26 10:00:00'])->list($this->user, [$other, $this->manga]), 'continue', 'title'),
        );
    }

    public function testWhatIsMissingCountsNowhere(): void
    {
        $this->read(2, 7, false, '-1 day');
        $this->read(3, 5, false, '-2 days');
        $this->parts[3]->setState(DiskState::Missing);
        PartOrder::apply($this->parts);

        $detail = $this->view(['parts' => '3', 'volumes' => '1', 'finished' => '0', 'missing' => '1'])->detail($this->user, $this->manga);

        $this->assertSame(['part_id' => 4, 'label' => 'Chapter 3', 'page' => 5], $detail['continue'], 'Not the one read last, which is gone');
        $this->assertSame(['present', 3, 1, 2, 1], [$detail['state']->value, $detail['parts_count'], $detail['volumes_count'], $detail['chapters_count'], $detail['missing_count']]);
        $this->assertSame([['Chapter 1', 'present'], ['Chapter 2', 'missing'], ['Chapter 3', 'present'], ['Chapter 4', 'present']], array_map(static fn (array $part): array => [$part['label'], $part['state']->value], $detail['parts']));
        $this->assertStringStartsWith('/cover?', $detail['parts'][3]['cover_url'], 'It may still be in the cache');
    }

    public function testASeriesThatIsGone(): void
    {
        $this->read(2, 7, false, '-1 day');
        $this->manga->setState(DiskState::Missing);
        array_walk($this->parts, static fn (Part $part) => $part->setState(DiskState::Missing));

        $view = $this->view(['parts' => '0', 'missing' => '4', 'lastRead' => '2026-12-26 10:00:00']);

        $this->assertSame([null, 0], [$view->list($this->user, [$this->manga])[0]['continue'], $view->list($this->user, [$this->manga])[0]['missing_count']]);
        $this->assertNull($view->detail($this->user, $this->manga)['continue']);
    }

    public function testASeriesBegunOnlyInPartsThatAreGoneIsNotBegun(): void
    {
        $this->read(2, 7, false, '-1 day');
        $this->parts[3]->setState(DiskState::Missing);

        $this->assertNull($this->view(['lastRead' => '2026-12-26 10:00:00'])->list($this->user, [$this->manga])[0]['continue']);
    }

    public function testTheSettingsOfTheLibrary(): void
    {
        $this->library()->setReadingMode(ReadingMode::Strip)->setReadingDirection(ReadingDirection::LeftToRight)->setPlainNumber(PlainNumber::Chapter);
        $keys = array_flip(['reading_mode', 'library_reading_mode', 'reading_direction', 'library_reading_direction', 'plain_number', 'library_plain_number']);

        $this->assertEquals(['reading_mode' => ReadingMode::Automatic, 'library_reading_mode' => ReadingMode::Strip, 'reading_direction' => ReadingDirection::Automatic, 'library_reading_direction' => ReadingDirection::LeftToRight, 'plain_number' => null, 'library_plain_number' => PlainNumber::Chapter], array_intersect_key($this->view()->detail($this->user, $this->manga), $keys));
    }

    public function testWhereTheSeriesComesFrom(): void
    {
        $this->assertNull($this->view()->detail($this->user, $this->manga)['original_url']);

        $this->manga->setOriginalUrl('https://example.com/title/1');
        $this->assertSame('https://example.com/title/1', $this->view()->detail($this->user, $this->manga)['original_url']);

        $this->manga->setTranslationGroup('Some Scans');
        $this->assertSame('Some Scans', $this->view()->detail($this->user, $this->manga)['translation_group']);
    }

    public function testTheReleases(): void
    {
        $this->assertNull($this->releases(), 'Only chapters');
        $this->parts[2]->setKind(PartKind::Volume);
        $this->assertNull($this->releases(), 'Never looked for');

        $checked = new \DateTimeImmutable('2026-12-20');
        $this->manga->setReleases(1995, [
            ['number' => 1.0, 'date' => '2021-11-09'],
            ['number' => 2.0, 'date' => '2022-01-11'],
            ['number' => 3.0, 'date' => '2027-03-02'],
        ], $checked);
        $this->assertSame([
            'mangabaka_id' => 1995,
            'checked' => $checked,
            'last_volume' => ['title' => 'Volume 3', 'date' => '2027-03-02'],
            'upcoming_volumes' => [['title' => 'Volume 3', 'date' => '2027-03-02']],
        ], $this->releases());
        foreach ([$this->view()->list($this->user, [$this->manga])[0], $this->view()->detail($this->user, $this->manga)] as $series) {
            $this->assertSame([[['title' => 'Volume 2', 'date' => '2022-01-11']], []], [$series['new_volumes'], $series['skipped_volumes']]);
        }

        $this->manga->setReleases(1995, [], $checked);
        $this->assertNull($this->releases()['last_volume'], 'No data, which is not "up to date"');
    }

    public function testTheSkippedVolumes(): void
    {
        foreach ($this->parts as $part) {
            $part->setKind(PartKind::Volume);
        }
        $this->parts[4]->setNumber(3.5);
        $skipped = fn (array $statistics): array => $this->view($statistics)->list($this->user, [$this->manga])[0]['skipped_volumes'];

        $this->assertSame([['title' => 'Volume 3', 'date' => null]], $skipped(['parts' => '4', 'volumes' => '4']));
        $this->assertSame([], $skipped(['parts' => '5', 'volumes' => '4']), 'A chapter can be of that volume');
    }

    public function testTheUpcomingVolumesOfEverySeries(): void
    {
        $this->parts[2]->setKind(PartKind::Volume);
        $this->save($other = new Series($this->library(2), 'Other'));
        $this->save(new Part($other, 'v01.cbz', PartType::Archive)->setKind(PartKind::Volume)->setNumber(1));
        $this->save($gone = new Series($this->library(), 'Gone')->setState(DiskState::Missing));
        $this->manga->setReleases(1, [['number' => 2.0, 'date' => '2027-05-01']], new \DateTimeImmutable());
        $other->setReleases(2, [['number' => 2.0, 'date' => '2026-01-01'], ['number' => 3.0, 'date' => '2027-03-02']], new \DateTimeImmutable());
        $gone->setReleases(3, [['number' => 2.0, 'date' => '2027-01-01']], new \DateTimeImmutable());

        $this->assertSame([
            ['title' => 'Volume 3', 'date' => '2027-03-02', 'series' => ['id' => $other->getId(), 'library_id' => 2, 'title' => 'Other']],
            ['title' => 'Volume 2', 'date' => '2027-05-01', 'series' => ['id' => 1, 'library_id' => 1, 'title' => 'Manga']],
        ], $this->view()->upcomingVolumes());
    }

    private function read(int $number, int $page, bool $finished, string $when): void
    {
        $progress = new Progress($this->parts[$number + 1], $this->user)->read($page, $finished);
        new \ReflectionProperty(Progress::class, 'lastRead')->setValue($progress, new \DateTimeImmutable($when . ' noon'));
        $this->save($progress);
    }

    /**
     * @return array{part_id: int, label: string, page: int}|null
     */
    private function toContinue(): ?array
    {
        return $this->view()->detail($this->user, $this->manga)['continue'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function releases(): ?array
    {
        return $this->view()->detail($this->user, $this->manga)['releases'];
    }

    /**
     * @param array<string, string> $statistics of the manga, as the driver gives them
     */
    private function view(array $statistics = []): SeriesView
    {
        $cacheManager = $this->createConfiguredStub(CacheManager::class, ['getBrowserPath' => '/cover', 'isStored' => true]);

        return new SeriesView($this->seriesRepository([1 => $statistics]), $this->partRepository(), $this->progressRepository(), $this->metadataView(new CoverUrlGenerator($cacheManager)), new NewVolumeFinder(new MockClock('2026-12-26')));
    }
}
