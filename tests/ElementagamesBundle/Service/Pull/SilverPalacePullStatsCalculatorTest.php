<?php

namespace App\Tests\ElementagamesBundle\Service\Pull;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\ElementagamesBundle\Service\Pull\SilverPalacePullStatsCalculator;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Model\Pull\PullOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Pity and summaries of Silver Palace banners, with the banner groups and rarity config of the real game service.
 */
class SilverPalacePullStatsCalculatorTest extends TestCase
{
    private SilverPalaceService $game;
    private SilverPalacePullStatsCalculator $calculator;
    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->game = new SilverPalaceService(new NullLogger());
        $this->calculator = new SilverPalacePullStatsCalculator();
    }

    /**
     * A stored row as ElementagamesPullRepository::findBannerRows() hydrates it.
     *
     * @return array<string, mixed>
     */
    private function row(string $pulledAt, int $level, string $name = 'Item', string $poolId = SilverPalaceService::POOL_STANDARD_REPERTOIRE, int $position = 0, ?string $bannerName = 'Standard Repertoire'): array
    {
        return [
            'id' => $this->nextId++,
            'poolId' => $poolId,
            'bannerName' => $bannerName,
            'pulledAt' => WallClockDateTimeImmutableType::fromString($pulledAt),
            'groupPosition' => $position,
            'itemName' => $name,
            'itemType' => 'Character',
            'level' => $level,
            'rarity' => SilverPalaceService::rarityForLevel($level),
            'isUp' => SilverPalaceService::isUpForLevel($level),
            'origin' => PullOrigin::Recorded,
        ];
    }

    /**
     * $count rows of the given level, one per minute from $start.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $count, string $start, int $level = 0, string $poolId = SilverPalaceService::POOL_STANDARD_REPERTOIRE): array
    {
        $rows = [];
        $time = WallClockDateTimeImmutableType::fromString($start);
        for ($i = 0; $i < $count; $i++) {
            $rows[] = $this->row($time->format('Y-m-d H:i:s'), $level, 'Blue ' . $i, $poolId);
            $time = $time->modify('+1 minute');
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function compute(array $rows, string $poolId = SilverPalaceService::POOL_STANDARD_REPERTOIRE, ?string $bannerName = null): array
    {
        $group = $this->game->getBannerGroup($poolId, $bannerName);

        return $this->calculator->compute($rows, $group, $this->game->getRarityConfig(), $this->game->getBannerPullLabels($poolId));
    }

    public function testOnAStandardBannerThePityCountsThePullsSinceTheLastFiveStar(): void
    {
        $rows = [
            ...$this->rows(9, '2026-11-01 10:00:00'),
            $this->row('2026-11-01 11:00:00', 3, 'First star'),
            ...$this->rows(4, '2026-11-02 10:00:00'),
            $this->row('2026-11-02 11:00:00', 1, 'Purple'),
            ...$this->rows(19, '2026-12-01 10:00:00'),
            $this->row('2026-12-01 11:00:00', 3, 'Second star'),
            ...$this->rows(7, '2026-12-02 10:00:00'),
        ];

        $computed = $this->compute($rows);
        $summary = $computed['summary'];

        self::assertSame('1001', $summary['key']);
        self::assertSame('Standard Repertoire', $summary['name']);
        self::assertSame('Revelations', $summary['pull_label']);
        self::assertSame(42, $summary['total_pulls']);
        self::assertSame(2, $summary['s_count']);
        self::assertSame(1, $summary['a_count']);
        self::assertSame(39, $summary['b_count']);
        self::assertSame(7, $summary['s_pity']);
        self::assertSame(80, $summary['s_max_pity']);
        self::assertSame(7, $summary['a_pity'], 'A 5★ also resets the 4★ pity');
        self::assertSame(10, $summary['a_max_pity']);
        self::assertSame(17.5, $summary['avg_s_pity'], '(10 + 25) / 2');
        self::assertSame(5.0, $summary['avg_a_pity']);
        self::assertSame(0, $summary['unknown_count']);
        self::assertSame(['Second star', 'First star'], array_column($summary['recent_s_pulls'], 'name'), 'Newest first');
        self::assertSame([25, 10], array_column($summary['recent_s_pulls'], 'pity'));
        self::assertSame('First star', $summary['oldest_s']['name']);
        self::assertSame(['Second star', 'First star'], array_column($computed['s_pulls'], 'name'));
        self::assertSame(['2026-11' => ['month' => '2026-11', 'total' => 15, 's_count' => 1, 'a_count' => 1], '2026-12' => ['month' => '2026-12', 'total' => 27, 's_count' => 1, 'a_count' => 0]], $computed['monthly']);

        $first = $computed['items'][9];
        self::assertSame(10, $first['pull_number']);
        self::assertSame(10, $first['pity']);
        self::assertSame('2026-11-01 11:00:00', $first['pulled_at']);
        self::assertSame('Standard Repertoire', $first['gacha_name']);
        self::assertSame('Character', $first['item_type_label']);
        self::assertNull($first['item_id'], 'No item ids: names only');
        self::assertSame('recorded', $first['origin']);
        self::assertNull($computed['items'][0]['pity'], 'A 3★ has no pity');
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function limitedBanners(): iterable
    {
        yield 'Limited Repertoire' => ['2001', 'Limited Repertoire', 100];
        yield 'Limited Monologue' => ['3001', 'Limited Monologue', 80];
    }

    #[DataProvider('limitedBanners')]
    public function testOnALimitedBannerOnlyTheFeaturedFiveStarResetsThePity(string $poolId, string $bannerName, int $hardPity): void
    {
        $rows = [
            ...$this->rows(29, '2026-12-01 10:00:00', 0, $poolId),
            $this->row('2026-12-01 11:00:00', 3, 'Lost 50/50', $poolId, bannerName: $bannerName),
            ...$this->rows(39, '2026-12-02 10:00:00', 0, $poolId),
            $this->row('2026-12-02 11:00:00', 4, 'Featured', $poolId, bannerName: $bannerName),
            ...$this->rows(14, '2026-12-03 10:00:00', 0, $poolId),
            $this->row('2026-12-03 11:00:00', 3, 'Lost again', $poolId, bannerName: $bannerName),
            ...$this->rows(5, '2026-12-04 10:00:00', 0, $poolId),
        ];

        $computed = $this->compute($rows, $poolId, $bannerName);
        $summary = $computed['summary'];

        self::assertSame($hardPity, $summary['s_max_pity']);
        self::assertSame(3, $summary['s_count']);
        self::assertSame(['Lost again', 'Featured', 'Lost 50/50'], array_column($computed['s_pulls'], 'name'));
        self::assertSame([15, 70, 30], array_column($computed['s_pulls'], 'pity'), 'A 5★ that is not the featured one leaves the count running');
        self::assertSame([false, true, false], array_column($computed['s_pulls'], 'is_up'));
        self::assertSame(20, $summary['s_pity'], 'Pulls since the featured 5★, the lost 50/50 after it included');
        self::assertSame(70.0, $summary['avg_s_pity'], 'Averaged over the featured 5★ only');
        self::assertSame(5, $summary['a_pity'], 'Any 5★ resets the 4★ pity');
    }

    public function testOnALimitedBannerAFiveStarOfUnknownRateUpResetsThePity(): void
    {
        $star = $this->row('2026-12-01 11:00:00', 3, 'Unknown star', '2001', bannerName: 'Limited Repertoire');
        $star['isUp'] = null;

        $summary = $this->compute([...$this->rows(9, '2026-12-01 10:00:00', 0, '2001'), $star, ...$this->rows(2, '2026-12-02 10:00:00', 0, '2001')], '2001', 'Limited Repertoire')['summary'];

        self::assertSame(2, $summary['s_pity']);
        self::assertSame(10.0, $summary['avg_s_pity']);
    }

    public function testEachPoolCountsItsOwnPity(): void
    {
        $debut = $this->compute([...$this->rows(30, '2026-11-01 10:00:00', 0, SilverPalaceService::POOL_DEBUT)], SilverPalaceService::POOL_DEBUT);

        self::assertSame('Debut Performance', $debut['summary']['name']);
        self::assertSame(30, $debut['summary']['s_pity']);
        self::assertSame(50, $debut['summary']['s_max_pity']);
        self::assertNull($debut['summary']['s_soft_pity']);
    }

    public function testATenPullCountsInPullOrder(): void
    {
        // findBannerRows() order: oldest second first, then the highest position (the oldest record of the second)
        $rows = [];
        for ($position = 9; $position >= 0; $position--) {
            $rows[] = $this->row('2026-12-10 20:00:00', $position === 2 ? 3 : 0, 'Ten ' . $position, position: $position);
        }

        $computed = $this->compute($rows);

        self::assertSame(8, $computed['items'][7]['pity'], 'Position 2 is the 8th pull of the 10-pull');
        self::assertSame('Ten 2', $computed['items'][7]['name']);
        self::assertSame(2, $computed['summary']['s_pity']);
    }

    public function testRateUpIsShownOnlyWhereTheBannerHasAFeaturedItem(): void
    {
        $limited = $this->compute([
            $this->row('2026-12-01 10:00:00', 4, 'Featured', '2001', bannerName: 'Limited Repertoire'),
            $this->row('2026-12-01 10:01:00', 3, 'Standard star', '2001', bannerName: 'Limited Repertoire'),
            $this->row('2026-12-01 10:02:00', 2, 'Featured purple', '2001', bannerName: 'Limited Repertoire'),
            $this->row('2026-12-01 10:03:00', 1, 'Purple', '2001', bannerName: 'Limited Repertoire'),
            $this->row('2026-12-01 10:04:00', 0, 'Blue', '2001', bannerName: 'Limited Repertoire'),
        ], '2001', 'Limited Repertoire');

        self::assertSame(100, $limited['summary']['s_max_pity']);
        self::assertSame(66, $limited['summary']['s_soft_pity']);
        self::assertSame([true, false, true, false, null], array_column($limited['items'], 'is_up'));

        $standard = $this->compute([
            $this->row('2026-12-01 10:00:00', 3, 'Standard star'),
            $this->row('2026-12-01 10:01:00', 4, 'Odd rate-up'),
            $this->row('2026-12-01 10:02:00', 1, 'Purple'),
        ]);

        self::assertSame([null, true, null], array_column($standard['items'], 'is_up'), 'No lost 50/50 on a standard banner');
    }

    public function testAnEmptyBannerHasZeroCounters(): void
    {
        $summary = $this->compute([])['summary'];

        self::assertSame(0, $summary['total_pulls']);
        self::assertSame(0, $summary['s_pity']);
        self::assertSame(0.0, $summary['avg_s_pity']);
        self::assertSame([], $summary['recent_s_pulls']);
        self::assertNull($summary['oldest_s']);
    }

    public function testFilterAndPaginateReturnsNewestFirst(): void
    {
        $items = $this->compute([
            ...$this->rows(12, '2026-11-01 10:00:00'),
            $this->row('2026-11-02 10:00:00', 3, 'Golden Lady'),
            $this->row('2026-11-02 10:01:00', 1, 'Purple Knight'),
        ])['items'];

        $page = $this->calculator->filterAndPaginate($items, [], null, 1, 5);
        self::assertSame(14, $page['total']);
        self::assertSame(['Purple Knight', 'Golden Lady', 'Blue 11', 'Blue 10', 'Blue 9'], array_column($page['items'], 'name'));

        self::assertSame(['Purple Knight', 'Golden Lady'], array_column($this->calculator->filterAndPaginate($items, [5, 4], null, 1, 15)['items'], 'name'));
        self::assertSame(['Golden Lady'], array_column($this->calculator->filterAndPaginate($items, [], 'golden', 1, 15)['items'], 'name'));
        self::assertSame(['Blue 1', 'Blue 0'], array_column($this->calculator->filterAndPaginate($items, [3], null, 3, 5)['items'], 'name'));
    }
}
