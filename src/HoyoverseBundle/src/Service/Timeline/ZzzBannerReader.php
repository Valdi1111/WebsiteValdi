<?php

namespace App\HoyoverseBundle\Service\Timeline;

use App\HoyoverseBundle\Service\Catalog\ZzzCatalog;

/**
 * Banners of Zenless Zone Zero.
 */
class ZzzBannerReader extends AbstractCatalogBannerReader
{
    public function __construct(ZzzCatalog $catalog)
    {
        parent::__construct($catalog, true);
    }

    public function getGame(): string
    {
        return 'zzz';
    }
}
