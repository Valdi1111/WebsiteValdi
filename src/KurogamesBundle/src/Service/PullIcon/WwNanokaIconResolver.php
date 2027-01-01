<?php

namespace App\KurogamesBundle\Service\PullIcon;

use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Game\PullItemPreviewResolverInterface;
use App\KurogamesBundle\Model\Catalog\WwCatalogItem;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\WutheringWavesService;

/**
 * Icons and full artworks of Wuthering Waves items on static.nanoka.cc, from the paths of the catalog (WwCatalog):
 * the round 256 px head icon and the splash art (2048x2032 on a transparent background) of a resonator, the 256 px
 * icon of a weapon, which has no larger artwork and previews its icon.
 *
 * Items are matched by game id only (the "resourceId" of the convene records): the catalog never calls the
 * network, so an item it does not know, or a catalog not built yet, has no image.
 */
class WwNanokaIconResolver implements PullItemPreviewResolverInterface
{
    public const string ASSET_BASE_URL = 'https://static.nanoka.cc/assets/ww/';

    public function __construct(
        private readonly WwCatalog $catalog,
    ) {
    }

    public static function getSupportedGameServices(): array
    {
        return [
            WutheringWavesService::class => 100,
        ];
    }

    public function resolveUrl(string|object $gameService, PullItemIconQuery $query): ?string
    {
        return self::toUrl($this->findItem($gameService, $query)?->iconPath);
    }

    public function resolvePreviewUrl(string|object $gameService, PullItemIconQuery $query): ?string
    {
        return self::toUrl($this->findItem($gameService, $query)?->previewPath);
    }

    public function getCatalogItems(string $gameService): iterable
    {
        foreach ($this->catalog->getItems() as $item) {
            yield new PullItemIconQuery(itemId: (string) $item->id, name: $item->name, itemType: $item->type);
        }
    }

    /**
     * @param class-string|object $gameService
     */
    private function findItem(string|object $gameService, PullItemIconQuery $query): ?WwCatalogItem
    {
        $itemId = trim((string) $query->itemId);
        if (!is_a($gameService, WutheringWavesService::class, true) || '' === $itemId || !ctype_digit($itemId) || strlen($itemId) > 10) {
            return null;
        }

        return $this->catalog->getItem((int) $itemId);
    }

    private static function toUrl(?string $path): ?string
    {
        return null === $path || '' === $path ? null : self::ASSET_BASE_URL.$path.'.webp';
    }
}
