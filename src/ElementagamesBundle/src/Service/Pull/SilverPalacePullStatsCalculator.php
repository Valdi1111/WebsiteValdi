<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Pull\PullOrigin;

/**
 * Pity and summary statistics of Silver Palace banners, in the JSON shape of the other providers' calculators so the
 * shared pulls page and pulls card work unchanged.
 *
 * Kept simple on purpose, as the pity rules are not verified: every record is one pull; the 5★ pity of a banner group
 * (one pool id) is the number of pulls since its last 5★, the 4★ pity the number since its last 4★ (or 5★ when the
 * rarity config says a 5★ resets it). The limits come from the banner group (SilverPalaceService::getBannerGroup()).
 *
 * Not computed: the Limited Repertoire guarantee is reported to count towards the featured character only (a standard
 * 5★ does not reset it), which would need a "pulls since the last rate-up 5★" counter; the shared JSON has no field
 * for it, so the banner shows the plain 5★ pity against that limit.
 *
 * Rate-up: a rate-up level (2 or 4) is shown as "UP"; a 4★/5★ that is not one is shown as a lost 50/50 (false) only in
 * a banner with a featured item, null elsewhere (a standard banner has no 50/50).
 */
class SilverPalacePullStatsCalculator
{
    private const int RECENT_S_PULLS = 50;

    /**
     * @param list<array<string, mixed>> $rows Rows of one pool, oldest first (ElementagamesPullRepository::findBannerRows())
     * @param array{key: string, name: string, categories: array<string>, s_max_pity: int, a_max_pity: int, rate_up?: bool} $bannerGroup
     * @param array{plural: string, singular: string} $pullLabels Unit counted by the banner
     * @return array{
     *     summary: array<string, mixed>,
     *     items: list<array<string, mixed>>,
     *     s_pulls: list<array<string, mixed>>,
     *     monthly: array<string, array{month: string, total: int, s_count: int, a_count: int}>
     * }
     */
    public function compute(array $rows, array $bannerGroup, RarityConfig $rarityConfig, array $pullLabels): array
    {
        $sRarity = $rarityConfig->getS()->getRarity();
        $aRarity = $rarityConfig->getA()->getRarity();
        $sResetsAPity = $rarityConfig->isSResetsAPity();

        $pullNumber = 0;
        $sPity = 0;
        $aPity = 0;
        $sCount = 0;
        $aCount = 0;
        $bCount = 0;
        $sPitySum = 0;
        $aPitySum = 0;
        $items = [];
        $sPulls = [];
        $monthly = [];

        foreach ($rows as $row) {
            $rarity = isset($row['rarity']) ? (int) $row['rarity'] : null;
            $pullNumber++;
            $sPity++;
            $aPity++;
            $pity = null;

            if ($rarity === $sRarity) {
                $pity = $sPity;
                $sCount++;
                $sPitySum += $pity;
                $sPity = 0;
                if ($sResetsAPity) {
                    $aPity = 0;
                }
            } elseif ($rarity === $aRarity) {
                $pity = $aPity;
                $aCount++;
                $aPitySum += $pity;
                $aPity = 0;
            } else {
                $bCount++;
            }

            $pulledAt = $row['pulledAt'] instanceof \DateTimeInterface
                ? $row['pulledAt']->format('Y-m-d H:i:s')
                : (string) $row['pulledAt'];
            $item = $this->mapItem($row, $bannerGroup, $pullNumber, $pity, $pulledAt);
            $items[] = $item;
            if ($rarity === $sRarity) {
                $sPulls[] = $item;
            }

            $month = substr($pulledAt, 0, 7);
            $monthly[$month] ??= ['month' => $month, 'total' => 0, 's_count' => 0, 'a_count' => 0];
            $monthly[$month]['total']++;
            $monthly[$month]['s_count'] += $rarity === $sRarity ? 1 : 0;
            $monthly[$month]['a_count'] += $rarity === $aRarity ? 1 : 0;
        }

        return [
            'summary' => [
                'key' => $bannerGroup['key'],
                'name' => $bannerGroup['name'],
                'categories' => $bannerGroup['categories'],
                'pull_label' => $pullLabels['plural'],
                'pull_singular_label' => $pullLabels['singular'],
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
                'recent_s_pulls' => array_slice(array_reverse($sPulls), 0, self::RECENT_S_PULLS),
                // No missing pulls feature: never any unknown pull
                'unknown_count' => 0,
                'oldest_s' => $sPulls[0] ?? null,
            ],
            'items' => $items,
            // Every 5★, newest first (recent_s_pulls is capped): the shareable card can show them all
            's_pulls' => array_reverse($sPulls),
            'monthly' => $monthly,
        ];
    }

    /**
     * Newest-first items filtered by rarity and name, then paginated.
     *
     * @param list<array<string, mixed>> $items Items as returned by compute() (oldest first)
     * @param list<int>                  $rarities
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function filterAndPaginate(array $items, array $rarities, ?string $search, int $page, int $limit): array
    {
        $raritySet = $rarities !== [] ? array_flip($rarities) : null;
        $search = $search !== null ? mb_strtolower(trim($search)) : '';

        $filtered = [];
        foreach (array_reverse($items) as $item) {
            if ($raritySet !== null && !isset($raritySet[(int) $item['rarity']])) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower((string) $item['name']), $search)) {
                continue;
            }
            $filtered[] = $item;
        }

        return [
            'items' => array_slice($filtered, max(0, ($page - 1) * $limit), $limit),
            'total' => count($filtered),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array{key: string, name: string, rate_up?: bool} $bannerGroup
     * @return array<string, mixed>
     */
    private function mapItem(array $row, array $bannerGroup, int $pullNumber, ?int $pity, string $pulledAt): array
    {
        $bannerName = isset($row['bannerName']) && trim((string) $row['bannerName']) !== '' ? (string) $row['bannerName'] : $bannerGroup['name'];
        $itemType = isset($row['itemType']) ? (string) $row['itemType'] : '';
        $origin = $row['origin'] ?? PullOrigin::Recorded;

        return [
            'id' => $row['id'],
            'pull_number' => $pullNumber,
            'pool_id' => (string) $row['poolId'],
            'gacha_name' => $bannerName,
            'pool_name' => $bannerName,
            // The game rows carry no item id: names and rarity only
            'item_id' => null,
            'item_type' => $itemType,
            'item_type_label' => $itemType !== '' ? $itemType : 'Unknown',
            'name' => (string) $row['itemName'],
            'rarity' => isset($row['rarity']) ? (int) $row['rarity'] : null,
            'level' => isset($row['level']) ? (int) $row['level'] : null,
            'pity' => $pity,
            'pulled_at' => $pulledAt,
            'origin' => $origin instanceof PullOrigin ? $origin->value : (string) $origin,
            'declared_pity' => null,
            'is_up' => self::isUpOf($row, $bannerGroup),
        ];
    }

    /**
     * The stored flag of a rate-up level, a lost 50/50 (false) only in a banner with a featured item.
     *
     * @param array<string, mixed> $row
     * @param array{rate_up?: bool} $bannerGroup
     */
    private static function isUpOf(array $row, array $bannerGroup): ?bool
    {
        if (!isset($row['isUp'])) {
            return null;
        }
        if ((bool) $row['isUp']) {
            return true;
        }

        return ($bannerGroup['rate_up'] ?? false) ? false : null;
    }
}
