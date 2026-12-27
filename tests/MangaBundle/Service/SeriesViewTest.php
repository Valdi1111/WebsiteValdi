<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\ListEntryView;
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
            'new_volumes' => [['title' => 'Volume 2', 'date' => '2022-01-11']],
            'upcoming_volumes' => [['title' => 'Volume 3', 'date' => '2027-03-02']],
        ], $this->releases());
        $this->assertSame(1, $this->view()->list($this->user, [$this->manga])[0]['new_volumes_count']);

        $this->manga->setReleases(1995, [], $checked);
        $this->assertNull($this->releases()['last_volume'], 'No data, which is not "up to date"');
    }

    public function testTheUpcomingVolumesOfEverySeries(): void
    {
        $this->parts[2]->setKind(PartKind::Volume);
        $this->save($other = new Series($this->library(2), 'Other'));
        $this->save(new Part($other, 'v01.cbz', PartType::Archive)->setKind(PartKind::Volume)->setNumber(1));
        $this->save($gone = new Series($this->library(), 'Gone')->setMissing(true));
        $this->manga->setReleases(1, [['number' => 2.0, 'date' => '2027-05-01']], new \DateTimeImmutable());
        $other->setReleases(2, [['number' => 2.0, 'date' => '2026-01-01'], ['number' => 3.0, 'date' => '2027-03-02']], new \DateTimeImmutable());
        $this->save($before = new Series($this->library(), 'Stored before the libraries'));
        new \ReflectionProperty($before, 'library')->setValue($before, null);
        $this->save(new Part($before, 'v01.cbz', PartType::Archive)->setKind(PartKind::Volume)->setNumber(1));
        $before->setReleases(4, [['number' => 2.0, 'date' => '2027-01-01']], new \DateTimeImmutable());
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
     * @param array{lastRead?: string} $statistics of the manga
     */
    private function view(array $statistics = []): SeriesView
    {
        $cacheManager = $this->createConfiguredStub(CacheManager::class, ['getBrowserPath' => '/cover']);

        return new SeriesView($this->seriesRepository([1 => $statistics]), $this->partRepository(), $this->progressRepository(), new CoverUrlGenerator($cacheManager), $this->createStub(ListEntryView::class), new NewVolumeFinder(new MockClock('2026-12-26')));
    }
}
