<?php

namespace App\HoyoverseBundle\Service\Pull\Importer;

use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Pull\ImportedPullRecord;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use App\HoyoverseBundle\Service\Pull\NanokaCatalogService;

/**
 * Builds the pull records of the Star Rail Station importers (CSV export and backup), which carry the same fields:
 * the real HoYoverse pull id, the item id and a UTC timestamp.
 */
class StarRailStationPullRecordFactory
{
    public function __construct(
        private readonly NanokaCatalogService $nanokaCatalog,
        private readonly HoyoverseServerTimezoneResolver $timezoneResolver,
    ) {
    }

    public function create(
        HoyoverseGameProfile $profile,
        string $importSource,
        string $pullId,
        string $itemId,
        int $rarity,
        \DateTimeImmutable $utcDateTime,
        string $gachaType,
        string $bannerId,
    ): ImportedPullRecord {
        $pulledAt = $this->timezoneResolver->utcToServerWallClock($utcDateTime, $profile);

        $catalogItem = $this->nanokaCatalog->findHsrItemById($itemId);
        $warning = null;

        if ($catalogItem !== null && $catalogItem['name'] !== '') {
            $name = $catalogItem['name'];
            $itemType = $catalogItem['item_type'];
        } else {
            $itemType = (strlen($itemId) >= 5 && str_starts_with($itemId, '2')) ? 'Light Cone' : 'Character';
            $name = sprintf('Unknown %s #%s', $itemType, $itemId);
            $warning = sprintf('Unresolved HSR item_id "%s" (saved as "%s").', $itemId, $name);
        }

        return new ImportedPullRecord(
            pullId: $pullId,
            gachaType: $gachaType,
            itemType: $itemType,
            itemId: $itemId,
            name: $name,
            rarity: $rarity,
            pulledAt: $pulledAt,
            rawPayload: [
                'id' => $pullId,
                'item_id' => $itemId,
                'rank_type' => (string) $rarity,
                'gacha_type' => $gachaType,
                'gacha_id' => $bannerId,
                'time' => $pulledAt->format('Y-m-d H:i:s'),
                'item_type' => $itemType,
                'name' => $name,
                '_import_source' => $importSource,
            ],
            isSyntheticId: false,
            warning: $warning,
        );
    }
}
