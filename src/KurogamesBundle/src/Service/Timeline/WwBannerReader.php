<?php

namespace App\KurogamesBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\KurogamesBundle\Service\Catalog\WwCatalog;

/**
 * Banners of Wuthering Waves from the stored catalog, which the catalog update of the same morning took from
 * irminsul.gg.
 */
class WwBannerReader implements TimelineReaderInterface
{
    private const array CATEGORIES = [
        WwCatalog::TYPE_RESONATOR => TimelineItem::CATEGORY_CHARACTER,
        WwCatalog::TYPE_WEAPON => TimelineItem::CATEGORY_WEAPON,
    ];

    private const int FEATURED_RARITY = 5;

    public function __construct(
        private readonly WwCatalog $catalog,
    ) {
    }

    public function getProvider(): string
    {
        return 'kurogames';
    }

    public function getGame(): string
    {
        return 'ww';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Banner];
    }

    public function read(): array
    {
        ['items' => $catalogItems, 'phases' => $phases] = $this->catalog->all();

        $items = [];
        foreach (self::CATEGORIES as $type => $category) {
            array_push($items, ...TimelineItem::fromPhases(array_map(
                static fn (array $phase): array => [...$phase, 'featured' => array_values(array_filter(array_map(
                    static fn (int $id): ?string => ($catalogItems[$id]['rarity'] ?? null) === self::FEATURED_RARITY ? $catalogItems[$id]['name'] : null,
                    $phase['up'],
                )))],
                $phases[$type] ?? [],
            ), $category));
        }

        return $items;
    }
}
