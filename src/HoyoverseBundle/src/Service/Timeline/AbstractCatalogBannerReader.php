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

    public function __construct(
        private readonly AbstractIrminsulCatalog $catalog,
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
                fn (array $phase): array => [...$phase, 'featured' => $this->namesOf($phase['up'])],
                $this->catalog->getPhases($catalogCategory),
            ), $category));
        }

        return $items;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function namesOf(array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            $item = $this->catalog->findItem($id);
            if ($item !== null) {
                $names[] = $item['display_name'] ?? $item['name'];
            }
        }

        return $names;
    }
}
