<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\HoyoverseBundle\Service\Catalog\GiCatalog;

/**
 * Banners of Genshin Impact.
 */
class GiBannerReader extends AbstractCatalogBannerReader
{
    public function __construct(GiCatalog $catalog)
    {
        parent::__construct($catalog, false);
    }

    public function getGame(): string
    {
        return 'gi';
    }
}
