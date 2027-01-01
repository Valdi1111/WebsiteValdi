<?php

namespace App\ElementagamesBundle\Service\PullIcon;

use App\ElementagamesBundle\Model\Catalog\SpCatalogItem;
use App\ElementagamesBundle\Service\Catalog\SpCatalog;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Game\PullItemPreviewResolverInterface;

/**
 * Icons and full artworks of Silver Palace items on api.everness.info, from the paths of the catalog (SpCatalog).
 *
 * Items are matched by English name, the only link between a pull record and the catalog. The resolver never calls the
 * network, so an item the catalog does not know, or a catalog not built yet, has no image.
 */
class SpEvernessIconResolver implements PullItemPreviewResolverInterface
{
    public function __construct(
        private readonly SpCatalog $catalog,
    ) {
    }

    public static function getSupportedGameServices(): array
    {
        return [
            SilverPalaceService::class => 100,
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
        foreach ($this->catalog->getNames() as $name => $type) {
            yield new PullItemIconQuery(name: (string) $name, itemType: $type);
        }
    }

    /**
     * @param class-string|object $gameService
     */
    private function findItem(string|object $gameService, PullItemIconQuery $query): ?SpCatalogItem
    {
        return is_a($gameService, SilverPalaceService::class, true) ? $this->catalog->findByName((string) $query->name) : null;
    }

    private static function toUrl(?string $path): ?string
    {
        return null === $path ? null : SpCatalog::ASSET_BASE_URL.$path.'.webp';
    }
}
