<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Service\Timeline\TimelineReaderInterface;
use App\HoyoverseBundle\Service\Catalog\AbstractIrminsulCatalog;

/**
 * Banners of a game from its stored catalog, which the catalog update of the same morning took from irminsul.gg.
 */
abstract class AbstractCatalogBannerReader implements TimelineReaderInterface
{
    private const array CATEGORIES = [
        AbstractIrminsulCatalog::CATEGORY_CHARACTER => TimelineItem::CATEGORY_CHARACTER,
        AbstractIrminsulCatalog::CATEGORY_WEAPON => TimelineItem::CATEGORY_WEAPON,
    ];

    /**
     * @param bool $hasGameIds whether the ids of irminsul.gg are the ones of the game
     */
    public function __construct(
        private readonly AbstractIrminsulCatalog $catalog,
        private readonly bool $hasGameIds,
    ) {
    }

    public function getProvider(): string
    {
        return 'hoyoverse';
    }

    public function getKinds(): array
    {
        return [TimelineKind::Banner];
    }

    public function read(): array
    {
        $items = [];
        foreach (self::CATEGORIES as $catalogCategory => $category) {
            array_push($items, ...TimelineItem::fromPhases(array_map(
                fn (array $phase): array => [...$phase, 'featured' => $this->itemsOf($phase['up'])],
                $this->catalog->getPhases($catalogCategory),
            ), $category));
        }

        return $items;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array{item_id: ?string, name: string}>
     */
    private function itemsOf(array $ids): array
    {
        $items = [];
        foreach ($ids as $id) {
            $item = $this->catalog->findItem($id);
            if ($item !== null) {
                $items[] = ['item_id' => $this->hasGameIds ? $id : null, 'name' => $item['display_name'] ?? $item['name']];
            }
        }

        return $items;
    }
}
