<?php

namespace App\KurogamesBundle\Service\Pull;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Model\Pull\PullTimelineEntry;
use App\GamesBundle\Service\Pull\PullGapPlanner;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Model\Catalog\WwBannerPhase;
use App\KurogamesBundle\Service\Catalog\WwCatalog;

/**
 * Pity and summary statistics of the Wuthering Waves convene banners, in the same JSON shape as the other
 * providers' calculators so the shared pulls pages work unchanged.
 *
 * One banner group per card pool type: the pity is shared by the banners of a type (concurrent featured banners
 * included). Every row is one convene. S = 5-star (resets the S pity), A = 4-star (resets the A pity, and so
 * does a 5-star: on real histories no 4-star comes later than 10 convenes after the last 4-star or 5-star). Filler rows (unknown pulls created by the realign step) count for the S pity, the pull numbers and
 * the monthly totals, are never B ("unknown_count"), carry no pity and restart the A pity.
 *
 * Rate-up: the stored flag first, else WwCatalog::isRateUpIn() at read time for 5-star and 4-star rows (null =
 * unknown or not applicable, never a lost 50/50). The featured types also list the catalog phases their pulls
 * fall in ("pools"): the pity is shared, so the breakdown only counts pulls and S per phase.
 *
 * Stored times are the server wall clock; the catalog needs the true instant and the limits of the profile's server,
 * hence the server timezone given to compute().
 */
class KurogamesPullStatsCalculator
{
    private const string FORMAT = 'Y-m-d H:i:s';

    private const array ITEM_TYPE_LABELS = [
        KurogamesPull::RESOURCE_TYPE_RESONATOR => 'Resonator',
        KurogamesPull::RESOURCE_TYPE_WEAPON => 'Weapon',
        KurogamesPull::RESOURCE_TYPE_UNKNOWN => 'Unknown',
    ];

    public function __construct(
        private readonly PullGapPlanner $planner,
        private readonly ?WwCatalog $catalog = null,
    ) {
    }

    /**
     * Whether a row counts as one pull for the S pity: every convene does, fillers included.
     *
     * @param array<string, mixed> $row
     */
    public function countsAsPull(array $row): bool
    {
        return true;
    }

    /**
     * Whether a row resets the S pity: a 5-star. Filler rows (rarity 0) never are.
     *
     * @param array<string, mixed> $row
     */
    public function isS(array $row): bool
    {
        return (int) ($row['rarity'] ?? 0) >= WwConveneBanners::RARITY_S;
    }

    /**
     * Rows of one banner type as entries of the shared missing pulls logic, with the same predicates as compute().
     *
     * @param list<array<string, mixed>> $rows Chronologically sorted rows of one banner type (oldest first)
     *
     * @return list<PullTimelineEntry>
     */
    public function toTimelineEntries(array $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            $entries[] = new PullTimelineEntry(
                id: (int) $row['id'],
                pulledAt: self::toWallClock($row['pulledAt']),
                origin: self::getOrigin($row),
                isS: $this->isS($row),
                countsAsPull: $this->countsAsPull($row),
                declaredPity: isset($row['declaredPity']) ? (int) $row['declaredPity'] : null,
                itemId: isset($row['resourceId']) ? (string) $row['resourceId'] : null,
                name: isset($row['name']) ? (string) $row['name'] : null,
            );
        }

        return $entries;
    }

    /**
     * @param list<array<string, mixed>>                                                                    $rows           Chronologically sorted rows of one banner type (oldest first)
     * @param array{key: string, name: string, categories: array<string>, s_max_pity: int, a_max_pity: int} $bannerGroup
     * @param \DateTimeZone|null                                                                            $serverTimezone Fixed-offset timezone of the profile's server; null leaves the catalog out (no rate-up, no pools)
     * @param \DateTimeImmutable|null                                                                       $now            Upper limit of the suggested dates (server wall clock); null = current server time
     *
     * @return array{
     *     summary: array<string, mixed>,
     *     items: list<array<string, mixed>>,
     *     s_pulls: list<array<string, mixed>>,
     *     monthly: array<string, array{month: string, total: int, s_count: int, a_count: int}>
     * }
     */
    public function compute(array $rows, array $bannerGroup, ?\DateTimeZone $serverTimezone = null, ?\DateTimeImmutable $now = null): array
    {
        $cardPoolType = (int) $bannerGroup['key'];
        $now ??= WallClockDateTimeImmutableType::fromDateTime(new \DateTimeImmutable('now', $serverTimezone ?? new \DateTimeZone('UTC')));
        $description = $this->planner->describe($this->toTimelineEntries($rows), $now);

        $phases = null !== $this->catalog && null !== $serverTimezone && \in_array($cardPoolType, WwConveneBanners::PHASED_TYPES, true)
            ? $this->catalog->getPhasesIn($cardPoolType, $serverTimezone)
            : [];

        $pullNumber = 0;
        $sPity = 0;
        $aPity = 0;
        $sCount = 0;
        $aCount = 0;
        $bCount = 0;
        $unknownCount = 0;
        $sPitySum = 0;
        $aPitySum = 0;
        $sPulls = [];
        $items = [];
        $monthly = [];
        $pools = [];
        $hasPhase = false;

        foreach ($rows as $row) {
            $rarity = (int) ($row['rarity'] ?? 0);
            $isFiller = PullOrigin::Filler === self::getOrigin($row);
            $isS = !$isFiller && $this->isS($row);
            $isA = !$isFiller && WwConveneBanners::RARITY_A === $rarity;

            ++$pullNumber;
            ++$sPity;
            ++$aPity;
            $pity = null;

            if ($isFiller) {
                // Unknown pull: never a B, no pity, and the As of the gap are unknown
                ++$unknownCount;
                $aPity = 0;
            } elseif ($isS) {
                $pity = $sPity;
                $sPitySum += $sPity;
                $sPity = 0;
                // A 5-star also satisfies the "4-star or above within 10" guarantee
                $aPity = 0;
                ++$sCount;
            } elseif ($isA) {
                $pity = $aPity;
                $aPitySum += $aPity;
                $aPity = 0;
                ++$aCount;
            } else {
                ++$bCount;
            }

            $pulledAt = self::toWallClock($row['pulledAt']);
            $pulledAtFormatted = $pulledAt->format(self::FORMAT);
            $pulledAtUtc = null !== $serverTimezone ? self::toUtc($pulledAt, $serverTimezone) : null;

            $phaseIndex = null !== $pulledAtUtc ? self::findPhaseIndex($phases, $pulledAtUtc) : null;
            $poolName = null !== $phaseIndex ? $this->phaseLabel($phases[$phaseIndex]) : $bannerGroup['name'];

            $item = [
                'id' => $row['id'],
                'pull_number' => $pullNumber,
                'gacha_type' => (string) $cardPoolType,
                'gacha_name' => $poolName,
                'pool_name' => $poolName,
                // item_id and item_type are also read by the pull item icon resolver
                'item_id' => isset($row['resourceId']) ? (string) $row['resourceId'] : null,
                'item_type' => (string) ($row['resourceType'] ?? KurogamesPull::RESOURCE_TYPE_UNKNOWN),
                'item_type_label' => self::getItemTypeLabel((string) ($row['resourceType'] ?? KurogamesPull::RESOURCE_TYPE_UNKNOWN)),
                'name' => $row['name'] ?? '',
                'rarity' => $rarity,
                'pity' => $pity,
                'pulled_at' => $pulledAtFormatted,
                'origin' => self::getOrigin($row)->value,
                'declared_pity' => isset($row['declaredPity']) ? (int) $row['declaredPity'] : null,
                'is_up' => $this->isUpOf($row, $cardPoolType, $isS || $isA, $pulledAtUtc, $serverTimezone),
            ];

            if ([] !== $phases) {
                $hasPhase = $hasPhase || null !== $phaseIndex;
                $item['pool_key'] = $this->addToPool($pools, $phases, $phaseIndex, $bannerGroup, $isS, $pulledAtFormatted, $serverTimezone);
            }

            if ($isS) {
                // Limits of the manual pull forms (the S item already carries declared_pity)
                $window = $description['windows'][(int) $row['id']] ?? null;
                if (null !== $window) {
                    $item += $window->toArray();
                }
                $sPulls[] = $item;
            }
            $items[] = $item;

            $month = substr($pulledAtFormatted, 0, 7);
            $monthly[$month] ??= ['month' => $month, 'total' => 0, 's_count' => 0, 'a_count' => 0];
            ++$monthly[$month]['total'];
            $monthly[$month]['s_count'] += $isS ? 1 : 0;
            $monthly[$month]['a_count'] += $isA ? 1 : 0;
        }

        return [
            'summary' => [
                'key' => $bannerGroup['key'],
                'name' => $bannerGroup['name'],
                'categories' => $bannerGroup['categories'],
                'pull_label' => WwConveneBanners::PULL_LABEL,
                'pull_singular_label' => WwConveneBanners::PULL_SINGULAR_LABEL,
                'total_pulls' => $pullNumber,
                's_count' => $sCount,
                'a_count' => $aCount,
                'b_count' => $bCount,
                's_pity' => $sPity,
                's_max_pity' => $bannerGroup['s_max_pity'],
                'a_pity' => $aPity,
                'a_max_pity' => $bannerGroup['a_max_pity'],
                'avg_s_pity' => $sCount > 0 ? round($sPitySum / $sCount, 2) : 0.0,
                'avg_a_pity' => $aCount > 0 ? round($aPitySum / $aCount, 2) : 0.0,
                'recent_s_pulls' => array_reverse($sPulls),
                'unknown_count' => $unknownCount,
                'open_window' => $description['open']->toArray(),
                'oldest_s' => $sPulls[0] ?? null,
            ] + ($hasPhase ? ['pools' => array_values($pools)] : []),
            'items' => $items,
            // Every S, newest first
            's_pulls' => array_reverse($sPulls),
            'monthly' => $monthly,
        ];
    }

    /**
     * Newest-first items filtered by rarity (0 = unknown pulls) and name (case-insensitive), then paginated.
     *
     * @param list<array<string, mixed>> $items    Items as returned by compute() (oldest first)
     * @param list<int>                  $rarities Empty: every rarity
     * @param ?string                    $pool     Key of a "pools" entry: only its rows; null for every row
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function filterAndPaginate(array $items, array $rarities, ?string $search, int $page, int $limit, ?string $pool = null): array
    {
        $raritySet = [] !== $rarities ? array_flip(array_map(intval(...), $rarities)) : null;
        $search = null !== $search ? mb_strtolower(trim($search)) : '';

        $filtered = [];
        foreach (array_reverse($items) as $item) {
            if (null !== $pool && ($item['pool_key'] ?? null) !== $pool) {
                continue;
            }
            if (null !== $raritySet && !isset($raritySet[(int) $item['rarity']])) {
                continue;
            }
            if ('' !== $search && !str_contains(mb_strtolower((string) $item['name']), $search)) {
                continue;
            }
            $filtered[] = $item;
        }

        return [
            'items' => \array_slice($filtered, max(0, ($page - 1) * $limit), $limit),
            'total' => \count($filtered),
        ];
    }

    public static function getItemTypeLabel(string $resourceType): string
    {
        return self::ITEM_TYPE_LABELS[$resourceType] ?? ucfirst($resourceType);
    }

    /**
     * Origin of a row: a PullOrigin case when hydrated by Doctrine, its string value, or missing (recorded).
     *
     * @param array<string, mixed> $row
     */
    public static function getOrigin(array $row): PullOrigin
    {
        $origin = $row['origin'] ?? null;
        if ($origin instanceof PullOrigin) {
            return $origin;
        }

        return \is_string($origin) ? (PullOrigin::tryFrom($origin) ?? PullOrigin::Recorded) : PullOrigin::Recorded;
    }

    /**
     * The instant of a server wall-clock value (digits tagged as UTC), in UTC.
     */
    public static function toUtc(\DateTimeImmutable $wallClock, \DateTimeZone $serverTimezone): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($wallClock->format(self::FORMAT), $serverTimezone))->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * Index of the phase a pull belongs to: among the phases active at its time (limits included), the one that
     * started last; phases starting together are told apart by their order in the catalog (the later one wins).
     * Null when no phase is active.
     *
     * @param list<WwBannerPhase> $phases
     */
    public static function findPhaseIndex(array $phases, \DateTimeImmutable $pulledAtUtc): ?int
    {
        $best = null;
        foreach ($phases as $index => $phase) {
            if ($phase->startAt > $pulledAtUtc || $phase->endAt < $pulledAtUtc) {
                continue;
            }
            if (null === $best || $phase->startAt >= $phases[$best]->startAt) {
                $best = $index;
            }
        }

        return $best;
    }

    private static function toWallClock(mixed $pulledAt): \DateTimeImmutable
    {
        return $pulledAt instanceof \DateTimeInterface
            ? WallClockDateTimeImmutableType::fromDateTime($pulledAt)
            : WallClockDateTimeImmutableType::fromString(trim((string) $pulledAt));
    }

    /**
     * Rate-up flag of a row: the stored one (manual pulls, sources), else the catalog for a 5-star or a 4-star.
     *
     * @param array<string, mixed> $row
     */
    private function isUpOf(array $row, int $cardPoolType, bool $isSOrA, ?\DateTimeImmutable $pulledAtUtc, ?\DateTimeZone $serverTimezone): ?bool
    {
        if (isset($row['isUp'])) {
            return (bool) $row['isUp'];
        }
        if (!$isSOrA || null === $this->catalog || null === $pulledAtUtc || null === $serverTimezone || !isset($row['resourceId'])) {
            return null;
        }

        return $this->catalog->isRateUpIn($cardPoolType, (int) $row['resourceId'], (int) $row['rarity'], $pulledAtUtc, $serverTimezone);
    }

    /**
     * Adds a row to the per-phase breakdown, in the shape of the other providers' "pools" plus the phase limits
     * (server wall clock). Rows outside every phase share one entry named after the banner group, without limits.
     *
     * @param array<string, array<string, mixed>> $pools
     * @param list<WwBannerPhase>                 $phases
     * @param array{name: string}                 $bannerGroup
     *
     * @return string key of the entry
     */
    private function addToPool(array &$pools, array $phases, ?int $phaseIndex, array $bannerGroup, bool $isS, string $pulledAt, ?\DateTimeZone $serverTimezone): string
    {
        // Overlapping phases can share their version: the catalog index tells them apart
        $key = null !== $phaseIndex ? 'phase:'.$phaseIndex : '';
        if (!isset($pools[$key])) {
            $phase = null !== $phaseIndex ? $phases[$phaseIndex] : null;
            $pools[$key] = [
                'key' => $key,
                'pool_id' => null !== $phase ? $phase->version.'#'.$phaseIndex : null,
                'pool_name' => null !== $phase ? $this->phaseLabel($phase) : $bannerGroup['name'],
                'pool_version' => null,
                'total_pulls' => 0,
                's_count' => 0,
                's_pity' => null,
                'a_pity' => null,
                'first_pulled_at' => $pulledAt,
                'last_pulled_at' => $pulledAt,
                'start_at' => null !== $phase && null !== $serverTimezone ? $phase->startAt->setTimezone($serverTimezone)->format(self::FORMAT) : null,
                'end_at' => null !== $phase && null !== $serverTimezone ? $phase->endAt->setTimezone($serverTimezone)->format(self::FORMAT) : null,
                // 5-star rate-ups of the phase (icons added by the controller)
                'featured' => null !== $phase ? $this->phaseFeatured($phase) : [],
            ];
        }

        ++$pools[$key]['total_pulls'];
        if ($isS) {
            ++$pools[$key]['s_count'];
        }
        $pools[$key]['last_pulled_at'] = $pulledAt;

        return $key;
    }

    /**
     * "version · title · featured names", without the parts the catalog does not have.
     */
    private function phaseLabel(WwBannerPhase $phase): string
    {
        return implode(' · ', array_filter(
            [$phase->version, (string) $phase->title, implode(', ', array_column($this->phaseFeatured($phase), 'name'))],
            static fn (string $part): bool => '' !== $part,
        ));
    }

    /**
     * 5-star rate-up items of a phase as pull-row-like entries, so the shared icon pipeline resolves them like
     * the pulls. Ids the catalog does not know and the 4-star rate-ups are left out.
     *
     * @return list<array{item_id: string, name: string, item_type: string, rarity: int}>
     */
    private function phaseFeatured(WwBannerPhase $phase): array
    {
        $featured = [];
        foreach ($phase->featured as $id) {
            $item = $this->catalog?->getItem((int) $id);
            if (null === $item || $item->rarity < WwConveneBanners::RARITY_S) {
                continue;
            }
            $featured[] = [
                'item_id' => (string) $item->id,
                'name' => $item->name,
                'item_type' => $item->type,
                'rarity' => $item->rarity,
            ];
        }

        return $featured;
    }
}
