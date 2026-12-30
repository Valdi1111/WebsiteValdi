<?php

namespace App\Tests\MangaBundle\Service;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\Dashboard;
use App\MangaBundle\Service\Release\NewVolumeFinder;
use App\MangaBundle\Service\SeriesView;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The rows of the home page, with the queries played on objects in memory; DashboardQueriesTest reads the queries.
 */
class DashboardTest extends TestCase
{
    use MangaDatabaseTrait;

    private User $user;
    private User $other;

    /** @var array<int, array<int, Progress>> by the id of the user, then of the part */
    private array $readings = [];

    /** @var array<string, int> how many times each query ran */
    private array $queries = [];

    protected function setUp(): void
    {
        $this->user = self::user(1);
        $this->other = self::user(2);
    }

    public function testTheSeriesReadLastFirstInEveryLibrary(): void
    {
        $first = $this->series('First', 1, chapters: 3);
        $second = $this->series('Second', 2, chapters: 3);
        $this->series('Never opened', 1, chapters: 3);
        $finished = $this->series('Finished', 1, chapters: 2);
        $this->read($this->user, $first, 2, 8, false, '-2 days');
        $this->read($this->user, $second, 1, 20, true, '-1 day');
        $this->read($this->user, $finished, 1, 20, true, '-1 hour');
        $this->read($this->user, $finished, 2, 20, true, '-1 hour');

        $items = $this->dashboard()->get($this->user)['continue'];

        $this->assertSame([
            ['series_id' => $second->getId(), 'library_id' => 2, 'title' => 'Second', 'label' => 'Chapter 2', 'page' => 1],
            ['series_id' => $first->getId(), 'library_id' => 1, 'title' => 'First', 'label' => 'Chapter 2', 'page' => 8],
        ], array_map(static fn (array $item): array => array_intersect_key($item, array_flip(['series_id', 'library_id', 'title', 'label', 'page'])), $items), 'The next part of the one finished, and nothing for the series with nothing left');
        $this->assertSame(40, $items[1]['page_count']);
        $this->assertSame($this->parts($first)[1]->getId(), $items[1]['part_id']);
        $this->assertStringStartsWith('/cover/' . $this->parts($first)[0]->getId() . '?', $items[1]['cover_url'], 'The cover of the series');
        $this->assertEquals(new \DateTimeImmutable('-2 days noon'), $items[1]['last_read']);
    }

    public function testNeitherOfTwoUsersSeesTheProgressOfTheOther(): void
    {
        $shared = $this->series('Shared', 1, chapters: 5);
        $mine = $this->series('Mine', 1, chapters: 2);
        $theirs = $this->series('Theirs', 1, chapters: 2);
        $this->read($this->user, $shared, 2, 7, false, '-2 days');
        $this->read($this->user, $mine, 1, 3, false, '-1 day');
        $this->read($this->other, $shared, 4, 9, false, '-1 day');
        $this->read($this->other, $theirs, 1, 5, false, '-2 days');

        $dashboard = $this->dashboard();
        $rows = static fn (User $user): array => array_map(static fn (array $item): array => [$item['title'], $item['label'], $item['page']], $dashboard->get($user)['continue']);

        $this->assertSame([['Mine', 'Chapter 1', 3], ['Shared', 'Chapter 2', 7]], $rows($this->user));
        $this->assertSame([['Shared', 'Chapter 4', 9], ['Theirs', 'Chapter 1', 5]], $rows($this->other));
        $this->assertSame([], $rows(self::user(3)));
    }

    /**
     * SeriesView says where the button "Continue" of a series leads. The home page works it out again, on fewer data.
     */
    public function testTheSamePlaceAsThePageOfTheSeries(): void
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20261228));
        $begun = [];
        for ($i = 0; $i < 150; ++$i) {
            $series = $this->series("Series $i", 1, chapters: $count = $random->getInt(1, 6));
            foreach ($this->parts($series) as $index => $part) {
                if ($random->getInt(1, 5) === 1) {
                    $part->setContent(0, 0, 0, 'Broken');
                }
                $part->setCounted($random->getInt(1, 4) > 1);
                if ($index === 0 || $random->getInt(0, 1) === 1) {
                    // Few days, so that some parts have the same time, as when they are marked together
                    $this->read($this->user, $series, $index + 1, $random->getInt(1, 40), $random->getInt(1, 3) > 1, sprintf('-%d days', $random->getInt(1, 3)));
                }
            }
            $begun[] = $series;
        }
        $cover = new CoverUrlGenerator($this->createConfiguredStub(CacheManager::class, ['getBrowserPath' => '/cover', 'isStored' => true]));
        $view = new SeriesView($this->seriesRepository(array_fill_keys(array_keys($this->series), ['lastRead' => '2026-12-26'])), $this->partRepository(), $this->readingRepository(), $this->metadataView($cover), new NewVolumeFinder(new MockClock()));
        $expected = array_filter(array_column($view->list($this->user, $begun), 'continue', 'id'));
        $this->assertGreaterThan(50, count($expected));
        $this->assertLessThan(150, count($expected), 'Some have nothing left');

        $actual = [];
        foreach ($this->dashboard(limit: 150)->get($this->user)['continue'] as $item) {
            $actual[$item['series_id']] = ['part_id' => $item['part_id'], 'label' => $item['label'], 'page' => $item['page']];
        }

        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    public function testWhatWasAddedTogether(): void
    {
        $many = $this->series('Many', 1, chapters: 53, created: '2026-12-20 05:00');
        foreach (array_slice($this->parts($many), 0, 3) as $part) {
            self::set($part, 'created', new \DateTimeImmutable('2026-12-18 05:00'));
        }
        // The scan went on for a while
        self::set($this->parts($many)[10], 'created', new \DateTimeImmutable('2026-12-19 23:00'));
        $volume = $this->series('Volume', 1, chapters: 3, created: '2026-12-01 05:00');
        $this->parts($volume)[2]->setKind(PartKind::Volume);
        self::set($this->parts($volume)[2], 'created', new \DateTimeImmutable('2026-12-22 05:00'));
        $mixed = $this->series('Mixed', 1, chapters: 4, created: '2026-12-10 05:00');
        $this->parts($mixed)[0]->setKind(PartKind::Volume);
        $gone = $this->series('One is gone', 1, chapters: 3, created: '2026-12-05 05:00');
        self::set($this->parts($gone)[2]->setState(DiskState::Missing), 'created', new \DateTimeImmutable('2026-12-27 05:00'));
        $notes = $this->series('With notes', 1, chapters: 2, created: '2026-12-02 05:00');
        $this->parts($notes)[1]->setCounted(false);
        $this->library(2);
        $this->series('Newest', 3, chapters: 1, created: '2026-12-26 05:00');
        $this->series('Missing', 3, chapters: 1, created: '2026-12-27 05:00')->setState(DiskState::Missing);

        $libraries = $this->dashboard()->get($this->user)['libraries'];

        $this->assertSame([[3, 'Library 3'], [1, 'Library 1']], array_map(static fn (array $library): array => [$library['id'], $library['name']], $libraries), 'The one with the newest addition first, without the empty one');
        $this->assertSame([
            ['Volume', 1, 1, 'Volume 3'],
            ['Many', 50, 0, null],
            ['Mixed', 4, 1, null],
            ['One is gone', 2, 0, null],
            ['With notes', 1, 0, 'Chapter 1'],
        ], array_map(static fn (array $item): array => [$item['title'], $item['parts_count'], $item['volumes_count'], $item['label']], $libraries[1]['items']));
        $this->assertEquals(new \DateTimeImmutable('2026-12-20 05:00'), $libraries[1]['items'][1]['created']);
        $this->assertSame([$many->getId(), 1], [$libraries[1]['items'][1]['series_id'], $libraries[1]['items'][1]['library_id']]);
        $this->assertSame(['Newest'], array_column($libraries[0]['items'], 'title'));
    }

    public function testTheQueriesDoNotGrowWithTheSeries(): void
    {
        $counts = [];
        foreach ([1, 25] as $count) {
            for ($i = 0; $i < $count; ++$i) {
                $this->read($this->user, $this->series("Series $count-$i", 1, chapters: 2), 1, 5, false, "-$i days");
            }
            $this->queries = [];
            $answer = $this->dashboard()->get($this->user);
            $counts[] = array_sum($this->queries);
        }

        $this->assertCount(20, $answer['continue']);
        $this->assertSame([9, 9], $counts);
    }

    private static function user(int $id): User
    {
        $user = new User();
        self::set($user, 'id', $id);

        return $user;
    }

    private static function set(object $entity, string $property, mixed $value): void
    {
        new \ReflectionProperty($entity, $property)->setValue($entity, $value);
    }

    private function series(string $title, int $library, int $chapters, string $created = '2026-01-01'): Series
    {
        $this->save($series = new Series($this->library($library), $title));
        for ($number = 1; $number <= $chapters; ++$number) {
            $this->save($part = new Part($series, "Chapter $number.zip", PartType::Archive));
            $part->setNumber($number)->setPosition($number)->setContent(40, 1, 1);
            self::set($part, 'created', new \DateTimeImmutable($created));
        }

        return $series;
    }

    /**
     * @return list<Part> also the missing ones
     */
    private function parts(Series $series): array
    {
        return array_values(array_filter($this->parts, static fn (Part $part): bool => $part->getSeries() === $series));
    }

    private function read(User $user, Series $series, int $number, int $page, bool $finished, string $when): void
    {
        $part = $this->parts($series)[$number - 1];
        $progress = new Progress($part, $user)->read($page, $finished);
        self::set($progress, 'lastRead', new \DateTimeImmutable("$when noon"));
        $this->readings[$user->getId()][$part->getId()] = $progress;
    }

    private function dashboard(?int $limit = null): Dashboard
    {
        $visible = fn (int $series): array => array_values(array_filter($this->parts, static fn (Part $part): bool => $part->getSeries()->getId() === $series && $part->isPresent()));

        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('findAll')->willReturnCallback($this->counted('libraries', fn (): array => array_values($this->libraries)));

        $series = $this->createStub(SeriesRepository::class);
        $series->method('findBy')->willReturnCallback($this->counted('recent', fn (array $criteria, array $order, int $limit): array => array_slice(array_values(array_filter(
            $this->series,
            static fn (Series $item): bool => $item->getLibrary() === $criteria['library'] && $item->isPresent(),
        )), 0, $limit)));
        $series->method('findIdsToContinue')->willReturnCallback($this->counted('to continue', function (User $user, int $most) use ($visible, $limit): array {
            $last = [];
            foreach ($this->series as $id => $item) {
                $parts = $visible($id);
                $read = array_intersect_key($this->readings[$user->getId()] ?? [], array_flip(array_map(static fn (Part $part): int => $part->getId(), $parts)));
                if ($read !== [] && array_any($parts, static fn (Part $part): bool => $part->isCounted() && $part->getError() === null && !($read[$part->getId()] ?? null)?->isFinished())) {
                    $last[$id] = max(array_map(static fn (Progress $progress): \DateTimeImmutable => $progress->getLastRead(), $read));
                }
            }
            arsort($last);

            return array_slice(array_keys($last), 0, $limit ?? $most);
        }));

        $parts = $this->createStub(PartRepository::class);
        $parts->method('findWithSeries')->willReturnCallback($this->counted('parts', fn (array $ids): array => array_intersect_key($this->parts, array_flip($ids))));
        $parts->method('findFirst')->willReturnCallback($this->counted('covers', static function (array $ids) use ($visible): array {
            $covers = array_map(static fn (int $id): ?Part => array_find($visible($id), static fn (Part $part): bool => $part->getError() === null), array_combine($ids, $ids));

            return array_filter($covers);
        }));
        $parts->method('findAdditions')->willReturnCallback($this->counted('additions', static function (array $ids) use ($visible): array {
            $rows = [];
            foreach ($ids as $id) {
                foreach (array_filter($visible($id), static fn (Part $part): bool => $part->isCounted()) as $part) {
                    $key = $id . $part->getCreated()->format('c');
                    // As the driver gives them
                    $rows[$key] ??= ['series' => $id, 'created' => $part->getCreated(), 'parts' => 0, 'volumes' => '0', 'part' => 0];
                    ++$rows[$key]['parts'];
                    $rows[$key]['volumes'] = (string) ($rows[$key]['volumes'] + ($part->getKind() === PartKind::Volume ? 1 : 0));
                    $rows[$key]['part'] = max($rows[$key]['part'], $part->getId());
                }
            }
            usort($rows, static fn (array $a, array $b): int => $b['created'] <=> $a['created']);

            return $rows;
        }));

        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('getBrowserPath')->willReturnCallback(static fn (string $path): string => "/cover/$path");
        $cacheManager->method('isStored')->willReturn(true);

        return new Dashboard($libraries, $series, $parts, $this->readingRepository(), $this->metadataView(new CoverUrlGenerator($cacheManager)));
    }

    private function readingRepository(): ProgressRepository
    {
        $repository = $this->createStub(ProgressRepository::class);
        $repository->method('findBySeries')->willReturnCallback($this->counted('progress', function (User $user, array $ids): array {
            $rows = [];
            foreach ($this->parts as $part) {
                if (in_array($part->getSeries()->getId(), $ids, true) && $part->isPresent()) {
                    $progress = $this->readings[$user->getId()][$part->getId()] ?? null;
                    $rows[] = ['id' => $part->getId(), 'series' => $part->getSeries()->getId(), 'error' => $part->getError(), 'counted' => $part->isCounted(), 'page' => $progress?->getPage(), 'finished' => $progress?->isFinished(), 'lastRead' => $progress?->getLastRead()];
                }
            }

            return $rows;
        }));
        $repository->method('findByParts')->willReturnCallback(fn (User $user, array $parts): array => array_intersect_key(
            $this->readings[$user->getId()] ?? [],
            array_flip(array_map(static fn (Part $part): int => $part->getId(), $parts)),
        ));

        return $repository;
    }

    private function counted(string $query, \Closure $answer): \Closure
    {
        return function (mixed ...$arguments) use ($query, $answer): array {
            $this->queries[$query] = ($this->queries[$query] ?? 0) + 1;

            return $answer(...$arguments);
        };
    }
}
