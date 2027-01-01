<?php

namespace App\HoyoverseBundle\Service\Catalog;

use App\GamesBundle\Service\PullImageWarmup;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\Pull\NanokaCatalogService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Rebuilds the Genshin Impact banner catalog (hoyoverse:gi-catalog:update and the gi_catalog_update task).
 */
class GiCatalogUpdater extends AbstractIrminsulCatalogUpdater
{
    public function __construct(
        GiCatalogBuilder $builder,
        GiCatalog $catalog,
        #[Target('hoyoverse.gi')]
        LoggerInterface $logger,
        NanokaCatalogService $items,
        PullImageWarmup $images,
    ) {
        parent::__construct($builder, $catalog, $logger, $items, $images, GenshinImpactService::GAME_BIZ);
    }
}
