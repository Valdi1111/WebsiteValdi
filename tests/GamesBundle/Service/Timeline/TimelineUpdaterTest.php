<?php

namespace App\Tests\GamesBundle\Service\Timeline;

use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Repository\TimelineEntryRepository;
use App\GamesBundle\Service\Timeline\TimelineUpdater;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

class TimelineUpdaterTest extends TestCase
{
    private const string NOW = '2027-01-01 12:00:00 UTC';

    /** @var list<TimelineEntry> */
    private array $stored = [];

    private static function item(string $key, string $start, string $end, TimelineKind $kind = TimelineKind::Event, ?string $name = null): TimelineItem
    {
        return new TimelineItem($kind, $key, $name ?? 'Item ' . $key, TimelineDate::fromTimestamp(strtotime($start . ' UTC')), TimelineDate::fromTimestamp(strtotime($end . ' UTC')));
    }

    private function updater(FakeTimelineReader ...$readers): TimelineUpdater
    {
        $repository = $this->createStub(TimelineEntryRepository::class);
        $repository->method('findOfGame')->willReturnCallback(fn (string $game, array $kinds): array => array_values(array_filter(
            $this->stored,
            static fn (TimelineEntry $entry): bool => $entry->getGame() === $game && in_array($entry->getKind(), $kinds, true),
        )));
        $repository->method('save')->willReturnCallback(function (array $added, array $removed): void {
            $this->stored = [...array_values(array_filter($this->stored, static fn (TimelineEntry $entry): bool => !in_array($entry, $removed, true))), ...$added];
        });

        return new TimelineUpdater($readers, $repository, new MockClock(self::NOW), new NullLogger());
    }

    /**
     * @return list<string>
     */
    private function storedKeys(): array
    {
        $keys = array_map(static fn (TimelineEntry $entry): string => $entry->getSourceKey(), $this->stored);
        sort($keys);

        return $keys;
    }

    public function testNewItemsAreStoredUnlessTheyAreOver(): void
    {
        $counts = $this->updater(new FakeTimelineReader([
            self::item('over', '2026-11-01', '2026-12-01'),
            self::item('running', '2026-12-20', '2027-01-10'),
            self::item('next', '2027-01-04', '2027-01-18'),
        ]))->update();

        $this->assertSame(['hsr' => 3], $counts);
        $this->assertSame(['next', 'running'], $this->storedKeys());
    }

    public function testAKnownItemIsCorrected(): void
    {
        $this->stored = [new TimelineEntry('hsr', self::item('1', '2026-12-20', '2027-01-10'))];

        $this->updater(new FakeTimelineReader([self::item('1', '2026-12-20', '2027-01-12', name: 'New name')]))->update();

        $this->assertCount(1, $this->stored);
        $this->assertSame('New name', $this->stored[0]->getName());
        $this->assertSame('2027-01-12', $this->stored[0]->getEnd()->toInstant(new \DateTimeZone('UTC'))->format('Y-m-d'));
    }

    public function testAnItemThatVanishesStaysOnlyWhenItHasStarted(): void
    {
        $this->stored = [
            new TimelineEntry('hsr', self::item('running', '2026-12-20', '2027-01-10')),
            new TimelineEntry('hsr', self::item('cancelled', '2027-01-04', '2027-01-18')),
            // Another kind, of another reader
            new TimelineEntry('hsr', self::item('banner', '2027-01-04', '2027-01-18', TimelineKind::Banner)),
        ];

        $this->updater(new FakeTimelineReader([self::item('other', '2027-01-05', '2027-01-10')]))->update();

        $this->assertSame(['banner', 'other', 'running'], $this->storedKeys());
    }

    /**
     * Neverness to Everness lists its next events in the notice of an update, which it can withdraw after some days.
     */
    public function testTheNextItemsStayWhenTheSourceHasNoneAtAll(): void
    {
        $this->stored = [new TimelineEntry('hsr', self::item('next', '2027-01-04', '2027-01-18'))];

        $this->updater(new FakeTimelineReader([self::item('running', '2026-12-20', '2027-01-10')]))->update();

        $this->assertSame(['next', 'running'], $this->storedKeys());
    }

    public function testTheSameKeyInTwoRegionsGivesTwoEntries(): void
    {
        $item = static fn (string $region, string $end): TimelineItem => new TimelineItem(TimelineKind::Event, '1', 'Event', TimelineDate::fromTimestamp(strtotime('2026-12-20 UTC')), TimelineDate::fromTimestamp(strtotime($end . ' UTC')), $region);
        $reader = new FakeTimelineReader([$item('SEA', '2027-01-06'), $item('US_EU', '2027-01-07')]);

        $this->updater($reader)->update();
        $this->updater($reader)->update();

        $this->assertSame(['SEA', 'US_EU'], array_map(static fn (TimelineEntry $entry): string => $entry->getRegion(), $this->stored));
    }

    public function testASourceThatFailsOrGivesNothingKeepsItsEntriesAndDoesNotStopTheOthers(): void
    {
        $this->stored = [
            new TimelineEntry('ake', self::item('next', '2027-01-04', '2027-01-18')),
            new TimelineEntry('ww', self::item('next', '2027-01-04', '2027-01-18')),
        ];
        $updater = $this->updater(
            // Not a RuntimeException: what a time out of range gives
            new FakeTimelineReader(new \InvalidArgumentException('down'), 'ake'),
            new FakeTimelineReader([], 'ww'),
            new FakeTimelineReader([self::item('1', '2026-12-20', '2027-01-10')]),
        );

        try {
            $updater->update();
            $this->fail('The task must fail, to be retried');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ake: down; ww: The source has no usable entry.', $e->getMessage());
        }
        $this->assertSame(['1', 'next', 'next'], $this->storedKeys());
    }

    public function testASourceWithoutOneOfItsKindsKeepsItsEntries(): void
    {
        $this->stored = [
            new TimelineEntry('tot', self::item('next', '2027-01-04', '2027-01-18', TimelineKind::Banner)),
            new TimelineEntry('tot', self::item('cancelled', '2027-01-04', '2027-01-18')),
        ];

        $counts = $this->updater(new FakeTimelineReader([self::item('1', '2027-01-03', '2027-01-10')], 'tot', kinds: [TimelineKind::Event, TimelineKind::Banner]))->update();

        $this->assertSame(['tot' => 1], $counts);
        $this->assertSame(['1', 'next'], $this->storedKeys());
    }

    public function testOnlyTheReadersOfTheProviderRun(): void
    {
        $items = [self::item('1', '2026-12-20', '2027-01-10')];

        $this->assertSame(['ake' => 1], $this->updater(new FakeTimelineReader($items), new FakeTimelineReader($items, 'ake', 'gryphline'))->update('gryphline'));
    }

    public function testALongDescriptionEndsWithAWord(): void
    {
        $item = static fn (?string $description): TimelineItem => new TimelineItem(TimelineKind::Event, '1', 'Event', TimelineDate::fromTimestamp(0), TimelineDate::fromTimestamp(1), label: str_repeat('x', 150), description: $description);
        $entry = new TimelineEntry('gi', $item(str_repeat('reward ', 100)));

        $this->assertLessThanOrEqual(500, mb_strlen((string) $entry->getDescription()));
        $this->assertStringEndsWith('reward…', (string) $entry->getDescription());
        $this->assertSame(100, mb_strlen((string) $entry->getLabel()));
        $this->assertNull(new TimelineEntry('gi', $item(null))->getDescription());
    }

    public function testBannersOfPhases(): void
    {
        $phase = static fn (string $version, array $featured, ?string $title = null): array => [
            'version' => $version, 'title' => $title, 'featured' => array_map(static fn (string $name): array => ['item_id' => null, 'name' => $name], $featured),
            'start' => ['at' => '2026-12-16 11:00:00', 'offset' => 8], 'end' => ['at' => '2027-01-05 17:59:59', 'offset' => null],
        ];

        $items = TimelineItem::fromPhases([
            $phase('1.4.1', ['Miyabi', 'Yanagi']),
            $phase('1.4.1', ['Harumasa'], 'Special'),
            $phase('1.4.2', []),
        ], TimelineItem::CATEGORY_CHARACTER);

        $this->assertSame(['character:1.4.1', 'character:1.4.1:2'], array_column($items, 'key'));
        $this->assertSame(['Miyabi, Yanagi', 'Harumasa'], array_column($items, 'name'));
        $this->assertSame([null, 'Special'], array_column($items, 'label'));
    }
}
