<?php

namespace App\KurogamesBundle\Model\Catalog;

/**
 * One resonator or weapon of the Wuthering Waves catalog.
 */
final readonly class WwCatalogItem
{
    /**
     * @param int         $id          Game id, the "resourceId" of the convene records
     * @param string      $type        KurogamesPull::RESOURCE_TYPE_RESONATOR or RESOURCE_TYPE_WEAPON
     * @param string|null $iconPath    Path of the round icon on the image source
     * @param string|null $previewPath Path of the full artwork (splash art) on the image source
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $rarity,
        public string $type,
        public ?string $iconPath = null,
        public ?string $previewPath = null,
    ) {
    }
}
