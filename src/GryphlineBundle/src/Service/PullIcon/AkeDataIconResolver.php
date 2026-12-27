<?php

namespace App\GryphlineBundle\Service\PullIcon;

use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Game\PullItemPreviewResolverInterface;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\GryphlineBundle\Service\Catalog\AkeCatalog;

/**
 * Icons and full artworks of Arknights: Endfield items on akedata.wiki, from the paths AkeCatalogBuilder stores in the
 * catalog. The resolver never calls the network: no catalog or an unknown item gives no image.
 */
class AkeDataIconResolver implements PullItemPreviewResolverInterface
{
    public function __construct(
        private readonly AkeCatalog $catalog,
    ) {
    }

    public static function getSupportedGameServices(): array
    {
        return [
            ArknightsEndfieldService::class => 100,
        ];
    }

    public function resolveUrl(string|object $gameService, PullItemIconQuery $query): ?string
    {
        return $this->supports($gameService) ? $this->catalog->getIconUrl((string) $query->itemId) : null;
    }

    public function resolvePreviewUrl(string|object $gameService, PullItemIconQuery $query): ?string
    {
        return $this->supports($gameService) ? $this->catalog->getPreviewUrl((string) $query->itemId) : null;
    }

    /**
     * @param class-string|object $gameService
     */
    private function supports(string|object $gameService): bool
    {
        return is_a($gameService, ArknightsEndfieldService::class, true);
    }
}
