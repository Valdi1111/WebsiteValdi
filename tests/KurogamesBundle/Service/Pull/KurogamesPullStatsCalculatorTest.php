<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\Pull\PullGapPlanner;
use App\KurogamesBundle\Service\Pull\KurogamesPullStatsCalculator;
use App\KurogamesBundle\Service\Pull\WwConveneBanners;
use App\Tests\KurogamesBundle\Service\Catalog\WwCatalogFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Pity (80, Beginner 50, 4-star 10), shared pity within a banner type, rate-up flags and phases from the catalog.
 *
 * Catalog fixture (featured resonator banner, Europe limits): 3.5.0 "Starpath Reverbs" (Jinhsi, whole version),
 * 3.5.1 (Yangyang: Xuanling, Aalto, first half), 3.5.2 (Lynae, Taoqi, second half): 3.5.0 overlaps the other two.
 */
class KurogamesPullStatsCalculatorTest extends TestCase
{
    private const int JINHSI = 1304;
    private const int XUANLING = 1610;
    private const int LYNAE = 1509;
    private const int VERINA = 1503;
    private const int AALTO = 1403;
    private const int VARIATION = 21020044;
    private const int FODDER = 21040023;

    private int $nextId = 1;

    private function createCalculator(bool $withCatalog = true): KurogamesPullStatsCalculator
    {
        return new KurogamesPullStatsCalculator(new PullGapPlanner(), $withCatalog ? WwCatalogFixture::builtCatalog(new ArrayAdapter()) : null);
    }

    private static function europe(): \DateTimeZone
    {
        return new \DateTimeZone('Etc/GMT-1');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $pulledAt, int $rarity, ?int $resourceId = self::FODDER, int $position = 0, string $type = 'weapon', PullOrigin $origin = PullOrigin::Recorded, ?bool $isUp = null): array
    {
        return [
            'id' => $this->nextId++,
            'cardPoolType' => 1,
            'pulledAt' => $pulledAt,
            'groupPosition' => $position,
            'resourceId' => $resourceId,
            'resourceType' => $type,
            'name' => 'Item '.$resourceId,
            'rarity' => $rarity,
            'origin' => $origin,
            'declaredPity' => null,
            'isUp' => $isUp,
        ];
    }

    /**
     * $count 3-star rows, one per minute from the given time.
     *
     * @return list<array<string, mixed>>
     */
    private function fodder(string $from, int $count): array
    {
        $rows = [];
        $time = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        for ($i = 0; $i < $count; ++$i) {
            $rows[] = $this->row($time->modify("+$i minutes")->format('Y-m-d H:i:s'), 3);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private static function group(int $type): array
    {
        return WwConveneBanners::getBannerGroups()[(string) $type];
    }

    public function testBannerGroupsCarryThePityLimits(): void
    {
        $groups = WwConveneBanners::getBannerGroups();

        $this->assertSame(array_map(strval(...), range(1, 13)), array_map(strval(...), array_keys($groups)));
        foreach ($groups as $key => $group) {
            $this->assertSame(5 === (int) $key ? 50 : 80, $group['s_max_pity'], 'S pity of type '.$key);
            $this->assertSame(10, $group['a_max_pity']);
            $this->assertSame([(string) $key], $group['categories']);
        }
        $this->assertSame('Featured Resonator Convene', $groups['1']['name']);
        $this->assertSame('Beginner Convene', $groups['5']['name']);

        $computed = $this->createCalculator(false)->compute([], self::group(5));
        $this->assertSame(50, $computed['summary']['s_max_pity']);
        $this->assertSame('Convenes', $computed['summary']['pull_label']);
    }

    public function testCountsThePityOfFiveAndFourStars(): void
    {
        $rows = [
            ...$this->fodder('2026-09-01 10:00:00', 7),
            $this->row('2026-09-01 10:10:00', 4, self::VARIATION),
            ...$this->fodder('2026-09-01 11:00:00', 9),
            $this->row('2026-09-01 11:10:00', 4, self::AALTO, type: 'resonator'),
            ...$this->fodder('2026-09-01 12:00:00', 2),
            $this->row('2026-09-01 12:10:00', 5, self::VERINA, type: 'resonator'),
            ...$this->fodder('2026-09-01 13:00:00', 3),
        ];

        $computed = $this->createCalculator(false)->compute($rows, self::group(1));
        $summary = $computed['summary'];

        $this->assertSame(24, $summary['total_pulls']);
        $this->assertSame([1, 2, 21], [$summary['s_count'], $summary['a_count'], $summary['b_count']]);
        $this->assertSame(3, $summary['s_pity'], 'Pulls since the 5-star');
        // The 5-star restarts the 4-star counter too
        $this->assertSame(3, $summary['a_pity']);
        $this->assertSame(21.0, $summary['avg_s_pity']);
        $this->assertSame(9.0, $summary['avg_a_pity']);
        $this->assertSame(80, $summary['s_max_pity']);
        $this->assertSame(66, $summary['s_soft_pity']);

        $pities = array_column(array_filter($computed['items'], static fn (array $item): bool => $item['rarity'] >= 4), 'pity');
        $this->assertSame([8, 10, 21], $pities);
        $this->assertSame(range(1, 24), array_column($computed['items'], 'pull_number'));
        $this->assertNull($computed['items'][0]['pity']);

        $s = $summary['recent_s_pulls'][0];
        $this->assertSame(['1503', 'resonator', 'Resonator', 5, '2026-09-01 12:10:00', 'recorded'], [$s['item_id'], $s['item_type'], $s['item_type_label'], $s['rarity'], $s['pulled_at'], $s['origin']]);
        $this->assertArrayHasKey('recorded_pity', $s, 'Window fields of the missing pulls forms');
        $this->assertSame($s['id'], $summary['oldest_s']['id']);
        $this->assertSame(['2026-09' => ['month' => '2026-09', 'total' => 24, 's_count' => 1, 'a_count' => 2]], $computed['monthly']);
        $this->assertArrayNotHasKey('pools', $summary, 'No catalog, no phases');
    }

    public function testThePityIsSharedByTheBannersOfAType(): void
    {
        // 79 pulls during the first half, the 80th during the second half: one pity for the whole type
        $rows = [
            ...$this->fodder('2026-07-20 10:00:00', 79),
            $this->row('2026-08-05 10:00:00', 5, self::LYNAE, type: 'resonator'),
            $this->row('2026-08-05 10:01:00', 3),
        ];

        $computed = $this->createCalculator()->compute($rows, self::group(1), self::europe());

        $this->assertSame(80, $computed['summary']['recent_s_pulls'][0]['pity']);
        $this->assertSame(1, $computed['summary']['s_pity']);
        $pools = array_column($computed['summary']['pools'], null, 'pool_name');
        $this->assertSame(79, $pools['3.5.1 · Yangyang: Xuanling']['total_pulls']);
        $this->assertSame(0, $pools['3.5.1 · Yangyang: Xuanling']['s_count']);
        $this->assertSame([2, 1], [$pools['3.5.2 · Lynae']['total_pulls'], $pools['3.5.2 · Lynae']['s_count']]);
        $this->assertNull($pools['3.5.2 · Lynae']['s_pity'], 'The pity is not split by phase');
    }

    public function testRateUpFlagsComeFromTheStoredValueThenFromTheCatalog(): void
    {
        $rows = [
            $this->row('2026-07-20 10:00:00', 5, self::JINHSI, type: 'resonator'),
            $this->row('2026-07-20 10:01:00', 5, self::XUANLING, type: 'resonator'),
            // Lost 50/50: Verina is no rate-up of an active phase
            $this->row('2026-07-20 10:02:00', 5, self::VERINA, type: 'resonator'),
            $this->row('2026-07-20 10:03:00', 4, self::AALTO, type: 'resonator'),
            // A weapon is never featured on the resonator banner
            $this->row('2026-07-20 10:04:00', 4, self::VARIATION),
            $this->row('2026-07-20 10:05:00', 3),
            // Stored flag: wins over the catalog
            $this->row('2026-07-20 10:06:00', 5, self::VERINA, type: 'resonator', isUp: true),
            // Outside every phase
            $this->row('2026-10-01 10:00:00', 5, self::JINHSI, type: 'resonator'),
            // No resource id (free-text manual S)
            $this->row('2026-10-01 10:01:00', 5, null, type: 'resonator', origin: PullOrigin::Manual),
        ];

        $computed = $this->createCalculator()->compute($rows, self::group(1), self::europe());

        $this->assertSame([true, true, false, true, false, null, true, null, null], array_column($computed['items'], 'is_up'));

        // Without the server timezone the catalog is left out: only stored flags
        $computed = $this->createCalculator()->compute($rows, self::group(1));
        $this->assertSame([null, null, null, null, null, null, true, null, null], array_column($computed['items'], 'is_up'));

        // The standard banner has no rate-up
        $computed = $this->createCalculator()->compute([$this->row('2026-07-20 10:00:00', 5, self::JINHSI, type: 'resonator')], self::group(3), self::europe());
        $this->assertNull($computed['items'][0]['is_up']);
        $this->assertArrayNotHasKey('pools', $computed['summary']);
    }

    public function testTheFiveStarsOfTheFeaturedResonatorBannerCarryTheirOutcome(): void
    {
        $rows = [
            $this->row('2026-07-20 10:00:00', 5, self::JINHSI, type: 'resonator'),
            $this->row('2026-07-20 10:01:00', 5, self::XUANLING, type: 'resonator'),
            $this->row('2026-07-20 10:02:00', 5, self::VERINA, type: 'resonator'),
            $this->row('2026-07-20 10:03:00', 4, self::AALTO, type: 'resonator'),
            $this->row('2026-07-20 10:04:00', 5, self::JINHSI, type: 'resonator'),
        ];

        $items = $this->createCalculator()->compute($rows, self::group(1), self::europe())['items'];
        $this->assertSame([null, 'win', 'loss', 'guarantee'], array_column($items, 'outcome'));
        $this->assertArrayNotHasKey('outcome', $items[3]);

        // The 5-star of the featured weapon banner is always the featured one: nothing to win or lose
        $items = $this->createCalculator()->compute([$this->row('2026-07-20 10:00:00', 5, isUp: true)], self::group(2), self::europe())['items'];
        $this->assertArrayNotHasKey('outcome', $items[0]);
    }

    public function testThePullTimeIsReadAsTheWallClockOfTheServer(): void
    {
        // 3.5.2 starts at 2026-07-30 10:00:00 server time: 09:30 UTC+1 is before it, the same digits in UTC+8 too
        $rows = [
            $this->row('2026-07-30 09:30:00', 3),
            $this->row('2026-07-30 10:30:00', 3),
        ];

        foreach ([self::europe(), new \DateTimeZone('Etc/GMT-8'), new \DateTimeZone('Etc/GMT+5')] as $timezone) {
            $computed = $this->createCalculator()->compute($rows, self::group(1), $timezone);
            $names = array_column($computed['summary']['pools'], 'total_pulls', 'pool_name');
            $this->assertSame(['3.5.1 · Yangyang: Xuanling' => 1, '3.5.2 · Lynae' => 1], $names, $timezone->getName());

            $second = array_column($computed['summary']['pools'], null, 'pool_name')['3.5.2 · Lynae'];
            $this->assertSame(['2026-07-30 10:00:00', '2026-08-19 11:59:59'], [$second['start_at'], $second['end_at']], 'Limits in server wall clock');
        }
    }

    public function testOverlappingPhasesAttachAPullToTheLatestStartedOne(): void
    {
        $rows = [
            // 3.5.0 and 3.5.1 start together: the later one of the catalog
            $this->row('2026-07-20 10:00:00', 5, self::JINHSI, type: 'resonator'),
            // 3.5.0 (version-long) and 3.5.2: the latest started
            $this->row('2026-08-05 10:00:00', 5, self::JINHSI, type: 'resonator'),
            $this->row('2026-08-05 10:01:00', 3),
            // After every phase
            $this->row('2026-10-01 10:00:00', 3),
        ];

        $computed = $this->createCalculator()->compute($rows, self::group(1), self::europe());
        $pools = $computed['summary']['pools'];

        $this->assertSame(['3.5.1 · Yangyang: Xuanling', '3.5.2 · Lynae', 'Featured Resonator Convene'], array_column($pools, 'pool_name'));
        $this->assertSame([1, 2, 1], array_column($pools, 'total_pulls'));
        $this->assertSame([1, 1, 0], array_column($pools, 's_count'));
        $this->assertSame([null, null], [$pools[2]['start_at'], $pools[2]['end_at']]);
        $this->assertSame([], $pools[2]['featured']);
        $this->assertNull($pools[2]['pool_id']);
        $this->assertNotSame($pools[0]['pool_id'], $pools[1]['pool_id']);

        // Only the 5-star rate-ups are listed, as pull-like rows for the icon pipeline (item_id = resource id)
        $this->assertSame([['item_id' => '1509', 'name' => 'Lynae', 'item_type' => 'resonator', 'rarity' => 5]], $pools[1]['featured']);
        $this->assertSame(['2026-08-05 10:00:00', '2026-08-05 10:01:00'], [$pools[1]['first_pulled_at'], $pools[1]['last_pulled_at']]);

        // Both pulls are rate-ups: Jinhsi is featured by the overlapping version-long phase
        $this->assertSame([true, true], [$computed['items'][0]['is_up'], $computed['items'][1]['is_up']]);
        $this->assertSame('3.5.2 · Lynae', $computed['items'][1]['pool_name']);

        // The list of one phase holds its pulls only
        $list = fn (string $pool, array $rarities = []): array => array_column($this->createCalculator()->filterAndPaginate($computed['items'], $rarities, null, 1, 15, $pool)['items'], 'pulled_at');
        $this->assertSame(
            [['2026-07-20 10:00:00'], ['2026-08-05 10:01:00', '2026-08-05 10:00:00'], ['2026-10-01 10:00:00']],
            array_map($list, array_column($pools, 'key')),
        );
        $this->assertSame(['2026-08-05 10:00:00'], $list($pools[1]['key'], [5]));
    }

    public function testFillerRowsCountAsPullsWithoutPityNorRarity(): void
    {
        $rows = [
            $this->row('2026-09-01 10:00:00', 0, null, -1, 'unknown', PullOrigin::Filler),
            $this->row('2026-09-01 10:00:00', 0, null, -2, 'unknown', PullOrigin::Filler),
            $this->row('2026-09-01 10:05:00', 3),
            $this->row('2026-09-01 10:06:00', 5, self::VERINA, type: 'resonator'),
        ];

        $calculator = $this->createCalculator(false);
        $computed = $calculator->compute($rows, self::group(3));

        $this->assertSame(4, $computed['summary']['total_pulls']);
        $this->assertSame(2, $computed['summary']['unknown_count']);
        $this->assertSame(1, $computed['summary']['b_count']);
        $this->assertSame(4, $computed['summary']['recent_s_pulls'][0]['pity']);
        $this->assertSame(['filler', 0, null], [$computed['items'][0]['origin'], $computed['items'][0]['rarity'], $computed['items'][0]['item_id']]);

        $entries = $calculator->toTimelineEntries($rows);
        $this->assertSame([false, false, false, true], array_map(static fn ($entry): bool => $entry->isS, $entries));
        $this->assertSame([true, true, true, true], array_map(static fn ($entry): bool => $entry->countsAsPull, $entries));
        $this->assertSame('1503', $entries[3]->itemId);
        $this->assertFalse($calculator->isS($rows[0]));
        $this->assertTrue($calculator->countsAsPull($rows[0]));
    }

    public function testFiltersAndPaginatesNewestFirst(): void
    {
        $calculator = $this->createCalculator(false);
        $items = $calculator->compute([
            $this->row('2026-09-01 10:00:00', 3),
            $this->row('2026-09-01 10:01:00', 4, self::VARIATION),
            $this->row('2026-09-01 10:02:00', 5, self::VERINA, type: 'resonator'),
            $this->row('2026-09-01 10:03:00', 0, null, -1, 'unknown', PullOrigin::Filler),
        ], self::group(1))['items'];

        $all = $calculator->filterAndPaginate($items, [], null, 1, 10);
        $this->assertSame(4, $all['total']);
        $this->assertSame('2026-09-01 10:03:00', $all['items'][0]['pulled_at']);

        $this->assertSame([5, 4], array_column($calculator->filterAndPaginate($items, [4, 5], null, 1, 10)['items'], 'rarity'));
        $this->assertSame([0], array_column($calculator->filterAndPaginate($items, [0], null, 1, 10)['items'], 'rarity'));
        $this->assertSame(1, $calculator->filterAndPaginate($items, [], ' item 1503 ', 1, 10)['total']);
        $page = $calculator->filterAndPaginate($items, [], null, 2, 3);
        $this->assertSame([4, 1], [$page['total'], \count($page['items'])]);
    }
}
