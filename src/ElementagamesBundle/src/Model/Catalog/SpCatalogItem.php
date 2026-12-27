<?php

namespace App\ElementagamesBundle\Model\Catalog;

/**
 * One character or Motive of the Silver Palace catalog.
 */
final readonly class SpCatalogItem
{
    /**
     * @param int         $id          Game id
     * @param string      $type        SpCatalog::TYPE_CHARACTER or TYPE_MOTIVE
     * @param string|null $iconPath    Path of the square icon on the image source
     * @param string|null $previewPath Path of the full artwork on the image source
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $type,
        public ?string $iconPath = null,
        public ?string $previewPath = null,
    ) {
    }
}
