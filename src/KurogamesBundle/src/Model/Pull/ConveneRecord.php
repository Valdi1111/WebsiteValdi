<?php

namespace App\KurogamesBundle\Model\Pull;

/**
 * One convene record normalized for the merge, from the convene record API or from a backup file.
 */
final readonly class ConveneRecord
{
    /**
     * @param int    $cardPoolType  1-13, the type requested from the API (never the localized text of the record)
     * @param string $pulledAt      Server wall clock "Y-m-d H:i:s"
     * @param int    $groupPosition Index among the records of the same second, 0 = most recent
     * @param string $resourceType  KurogamesPull::RESOURCE_TYPE_*
     * @param string $source        KurogamesPull::SOURCE_*
     */
    public function __construct(
        public int $cardPoolType,
        public string $pulledAt,
        public int $groupPosition,
        public int $resourceId,
        public string $resourceType,
        public string $name,
        public int $rarity,
        public string $source,
    ) {
    }

    public function getIdentityKey(): string
    {
        return $this->pulledAt.'|'.$this->groupPosition;
    }
}
