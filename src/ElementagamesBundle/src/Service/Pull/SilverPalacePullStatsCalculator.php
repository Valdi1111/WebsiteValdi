<?php

namespace App\ElementagamesBundle\Service\Pull;

use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Pull\PullOrigin;

/**
 * Pity and summary statistics of Silver Palace banners, in the JSON shape of the other providers' calculators so the
 * shared pulls page and pulls card work unchanged.
 *
 * Every record is one pull, and each banner group (one pool id) counts on its own. A pool id is a kind of banner, not
 * one rotation: the game's count carries over to the next banner of the same kind, and so does this one. The limits
 * come from the banner group (SilverPalaceService::getBannerGroup()).
 *
 * 5★ pity:
 * - on a banner without a featured item, the number of pulls since its last 5★;
 * - on a banner with one (Limited-Time Repertoire, Limited-Time Monologue), the number of pulls since its last
 *   featured 5★: the game guarantees the featured item at the hard pity, and a 5★ that is not it does not reset that
 *   count (confirmed from the game by the user, 2026-12-18). A 5★ whose rate-up flag is unknown is taken as the
 *   featured one. The rate-up flag comes from the game level (4 = featured 5★, 3 = other 5★): no level 3 has been seen
 *   on a limited banner yet.
 *
 * The pity of a 5★ is the count when it came; the average 5★ pity is taken over the 5★ that reset the count (on a
 * limited banner the featured ones: the pulls each featured item took). The 4★ pity is the number of pulls since the
 * last 4★, or 5★ of any kind when the rarity config says a 5★ resets it.
 *
 * Rate-up: a rate-up level (2 or 4) is shown as "UP"; a 4★/5★ that is not one is shown as a lost rate-up (false) only
 * in a banner with a featured item, null elsewhere (a standard banner has none). On a limited banner the featured 5★
 * and another 5★ start at the same chance, and only the featured one rises from the soft pity (see
 * SilverPalaceService::BANNER_KINDS): nothing is guaranteed after another 5★ but the featured one at the hard pity.
 */
class SilverPalacePullStatsCalculator
{
    private const int RECENT_S_PULLS = 50;

    /**
     * @param list<array<string, mixed>> $rows Rows of one pool, oldest first (ElementagamesPullRepository::findBannerRows())
     * @param array{key: string, name: string, categories: array<string>, s_max_pity: int, s_soft_pity?: ?int, a_max_pity: int, rate_up?: bool} $bannerGroup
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
        $rateUp = (bool) ($bannerGroup['rate_up'] ?? false);

        $pullNumber = 0;
        $sPity = 0;
        $aPity = 0;
        $sCount = 0;
        // 5★ that reset the 5★ pity: every one, or on a limited banner the featured ones
        $resetSCount = 0;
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
                if (!$rateUp || !isset($row['isUp']) || (bool) $row['isUp']) {
                    $resetSCount++;
                    $sPitySum += $pity;
                    $sPity = 0;
                }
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
                'avg_s_pity' => $resetSCount > 0 ? round($sPitySum / $resetSCount, 2) : 0.0,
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
     * The stored flag of a rate-up level, a lost rate-up (false) only in a banner with a featured item.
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
