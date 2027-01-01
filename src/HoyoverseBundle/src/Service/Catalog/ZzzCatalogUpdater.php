<?php

namespace App\HoyoverseBundle\Service\Catalog;

use App\GamesBundle\Service\PullImageWarmup;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use App\HoyoverseBundle\Service\Pull\NanokaCatalogService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Rebuilds the Zenless Zone Zero banner catalog (hoyoverse:zzz-catalog:update and the zzz_catalog_update task).
 */
class ZzzCatalogUpdater extends AbstractIrminsulCatalogUpdater
{
    public function __construct(
        ZzzCatalogBuilder $builder,
        ZzzCatalog $catalog,
        #[Target('hoyoverse.zzz')]
        LoggerInterface $logger,
        NanokaCatalogService $items,
        PullImageWarmup $images,
    ) {
        parent::__construct($builder, $catalog, $logger, $items, $images, ZenlessZoneZeroService::GAME_BIZ);
    }
}
