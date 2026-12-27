<?php

namespace App\GamesBundle\Service\Pull;

/**
 * Filters and pages of the pulls list, the same for every provider's stats calculator.
 */
trait PullListFilterTrait
{
    /**
     * Newest-first items filtered by rarity (0 = unknown pulls) and name (case-insensitive), then paginated. Bonus
     * entries ("bonus_label") are not pulls, so the rarity filter (the pull pages always send one) never hides them; the
     * name search does.
     *
     * @param list<array<string, mixed>> $items    Items as returned by compute() (oldest first)
     * @param list<int>                  $rarities Empty: every rarity
     * @param ?string                    $pool     Key of a "pools" entry: only its rows; null for every row
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function filterAndPaginate(array $items, array $rarities, ?string $search, int $page, int $limit, ?string $pool = null): array
    {
        $search = mb_strtolower(trim($search ?? ''));

        $filtered = [];
        foreach (array_reverse($items) as $item) {
            if ($pool !== null && ($item['pool_key'] ?? null) !== $pool) {
                continue;
            }
            if ($rarities !== [] && !isset($item['bonus_label']) && !\in_array($this->getFilterRarity($item), $rarities, true)) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower((string) $item['name']), $search)) {
                continue;
            }
            $filtered[] = $item;
        }

        return [
            'items' => \array_slice($filtered, max(0, ($page - 1) * $limit), $limit),
            'total' => \count($filtered),
        ];
    }

    /**
     * Rarity an item is filtered by. Null: it matches no rarity.
     *
     * @param array<string, mixed> $item
     */
    protected function getFilterRarity(array $item): ?int
    {
        return isset($item['rarity']) ? (int) $item['rarity'] : null;
    }
}
