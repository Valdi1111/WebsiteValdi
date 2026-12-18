<?php

namespace App\ElementagamesBundle\Model\Pull;

/**
 * One normalized pull record produced by an importer, ready to be merged into the stored history.
 */
final readonly class ImportedPullRecord
{
    /**
     * @param string                    $poolId        Banner (pool) id of the export, always a string ("1001", "unknown")
     * @param string                    $pulledAt      Wall-clock "Y-m-d H:i:s" exactly as exported (game server time)
     * @param int                       $groupPosition Index among the records of the same second, 0 = most recent
     * @param int                       $level         Raw game level (0-4)
     * @param int                       $rarity        5, 4 or 3 (stars)
     * @param bool|null                 $isUp          From the level: true for 2/4, false for 1/3, null for 0
     * @param array<string, mixed>|null $rawPayload    The game row as exported
     */
    public function __construct(
        public string $poolId,
        public ?string $bannerName,
        public string $pulledAt,
        public int $groupPosition,
        public string $itemName,
        public ?string $itemType,
        public int $level,
        public int $rarity,
        public ?bool $isUp,
        public string $exporterVersion,
        public ?array $rawPayload = null,
    ) {
    }

    public function getIdentityKey(): string
    {
        return self::buildIdentityKey($this->pulledAt, $this->groupPosition);
    }

    /**
     * What an import compares with the stored row of the same identity: a stored row with the same fingerprint is
     * left untouched (no write at all), any other is rewritten by the file.
     */
    public function getFingerprint(): string
    {
        return self::buildFingerprint($this->itemName, $this->itemType, $this->level, $this->bannerName);
    }

    public static function buildIdentityKey(string $pulledAt, int $groupPosition): string
    {
        return $pulledAt . '|' . $groupPosition;
    }

    public static function buildFingerprint(string $itemName, ?string $itemType, int $level, ?string $bannerName): string
    {
        return json_encode([$itemName, $itemType, $level, $bannerName], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
