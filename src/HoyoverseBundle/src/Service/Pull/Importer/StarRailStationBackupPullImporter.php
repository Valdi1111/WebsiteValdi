<?php

namespace App\HoyoverseBundle\Service\Pull\Importer;

use App\GamesBundle\Model\Pull\PullBackupSource;
use App\GamesBundle\Model\Pull\PullBackupValidationResult;
use App\GamesBundle\Service\Pull\LzStringDecoder;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Model\Pull\ImportedPullRecord;
use App\HoyoverseBundle\Model\Pull\SelectablePullBackupImporterInterface;
use App\HoyoverseBundle\Service\HonkaiStarRailService;

/**
 * Imports the backup file of starrailstation.com (starrailstation-backup_<date>.dat). Unlike the CSV export, the backup
 * holds every warp type, Collaboration Warps included, and every profile the user keeps on the site.
 *
 * The file is "srs" followed by an LZ-String compressToUTF16() payload of a JSON document:
 * - "version": 2, "profiles": {"<key>": {"id", "name", "key"}}, "curAccountIdx": key of the active profile;
 * - "data.stores.<key>_warp-v2.items_<gachaType>": the warps of a profile, one list per warp type. Each warp has the
 *   real HoYoverse pull id ("uid"), "itemId", "timestamp" (epoch milliseconds, UTC), "gachaType", "gachaId",
 *   "rarity" and "manual" (added by hand on the site, without a real pull id: skipped).
 */
class StarRailStationBackupPullImporter implements SelectablePullBackupImporterInterface
{
    private const string FILE_PREFIX = 'srs';
    private const int SUPPORTED_VERSION = 2;
    private const string WARP_STORE_SUFFIX = '_warp-v2';
    /** A backup of about 5,600 warps weighs 240 KB: the cap keeps the decoding within the request's memory. */
    private const int MAX_FILE_BYTES = 4194304; // 4 MiB

    /** @var array{hash: string, backup: array{active: ?string, profiles: list<array{key: string, name: string, items: list<array{uid: string, itemId: string, timestamp: int, gachaType: string, gachaId: string, rarity: int}>, manualCount: int}>}}|null */
    private ?array $lastDecoded = null;

    public function __construct(
        private readonly LzStringDecoder $lzString,
        private readonly StarRailStationPullRecordFactory $recordFactory,
    ) {
    }

    public static function getKey(): string
    {
        return 'star_rail_station_backup';
    }

    public function getLabel(): string
    {
        return 'Star Rail Station (Backup)';
    }

    public function getDescription(): string
    {
        return 'Export a backup from starrailstation.com (Warp Tracker -> settings (gear icon) -> Backups -> Export Backup) '
            . 'and upload the resulting starrailstation-backup_<date>.dat file. '
            . 'Unlike the CSV export, the backup includes the Collaboration Warps. '
            . 'It holds all your Star Rail Station profiles: you choose which ones to import.';
    }

    public function getAcceptedExtensions(): array
    {
        return ['.dat'];
    }

    public static function getSupportedGameServices(): array
    {
        return [HonkaiStarRailService::class];
    }

    public function validate(string $filePath): PullBackupValidationResult
    {
        try {
            $backup = $this->decode($filePath);
        } catch (\InvalidArgumentException $e) {
            return PullBackupValidationResult::fail($e->getMessage());
        }

        $uids = [];
        foreach ($backup['profiles'] as $profile) {
            foreach ($profile['items'] as $item) {
                $uids[$item['uid']] = true;
            }
        }

        if ($uids === []) {
            return PullBackupValidationResult::fail('No warp records found in this Star Rail Station backup.');
        }

        return PullBackupValidationResult::ok(count($uids));
    }

    public function listSources(string $filePath): array
    {
        $backup = $this->decode($filePath);

        $sources = [];
        foreach ($backup['profiles'] as $profile) {
            if ($profile['items'] === []) {
                continue;
            }

            $timestamps = array_column($profile['items'], 'timestamp');
            $sources[] = new PullBackupSource(
                key: $profile['key'],
                name: $profile['name'],
                pullCount: count($profile['items']),
                active: $profile['key'] === $backup['active'],
                firstPulledAt: $this->toUtcDateTime(min($timestamps)),
                lastPulledAt: $this->toUtcDateTime(max($timestamps)),
            );
        }

        return $sources;
    }

    /**
     * Without a choice of profiles, a backup with a single profile holding warps is imported whole; with more than one
     * the caller must pick them through parseSources().
     */
    public function parse(HoyoverseGameProfile $profile, string $filePath): array
    {
        $sources = $this->listSources($filePath);
        if (count($sources) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'This Star Rail Station backup holds %d profiles with warps (%s): choose which ones to import.',
                count($sources),
                implode(', ', array_map(static fn (PullBackupSource $s): string => sprintf('%s "%s"', $s->key, $s->name), $sources))
            ));
        }

        return $this->parseSources($profile, $filePath, [$sources[0]->key]);
    }

    public function parseSources(HoyoverseGameProfile $profile, string $filePath, array $sourceKeys): array
    {
        $backup = $this->decode($filePath);

        $profilesByKey = [];
        foreach ($backup['profiles'] as $backupProfile) {
            if ($backupProfile['items'] !== []) {
                $profilesByKey[$backupProfile['key']] = $backupProfile;
            }
        }

        $sourceKeys = array_values(array_unique(array_map('strval', $sourceKeys)));
        if ($sourceKeys === []) {
            throw new \InvalidArgumentException('Choose at least one Star Rail Station profile to import.');
        }

        $unknown = array_diff($sourceKeys, array_keys($profilesByKey));
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown Star Rail Station profile(s) "%s": the backup has %s.',
                implode('", "', $unknown),
                $profilesByKey !== [] ? implode(', ', array_map('strval', array_keys($profilesByKey))) : 'no profile with warps'
            ));
        }

        $records = [];
        /** @var array<string, true> $seenUids */
        $seenUids = [];
        $manualCount = 0;

        foreach ($sourceKeys as $sourceKey) {
            $backupProfile = $profilesByKey[$sourceKey];
            $manualCount += $backupProfile['manualCount'];

            foreach ($backupProfile['items'] as $item) {
                // The same warp is found in every profile that holds a copy of the account
                if (isset($seenUids[$item['uid']])) {
                    continue;
                }
                $seenUids[$item['uid']] = true;

                $records[] = $this->recordFactory->create(
                    profile: $profile,
                    importSource: self::getKey(),
                    pullId: $item['uid'],
                    itemId: $item['itemId'],
                    rarity: $item['rarity'],
                    utcDateTime: $this->toUtcDateTime($item['timestamp']),
                    gachaType: $item['gachaType'],
                    bannerId: $item['gachaId'],
                );
            }
        }

        if ($manualCount > 0) {
            $records = $this->attachWarning($records, sprintf(
                'Skipped %d warp(s) added by hand on Star Rail Station: they have no HoYoverse pull id.',
                $manualCount
            ));
        }

        return $records;
    }

    /**
     * Decodes the backup and checks its schema. The result of the last file is kept, as one request validates the
     * file and then lists or parses it.
     *
     * @return array{active: ?string, profiles: list<array{key: string, name: string, items: list<array{uid: string, itemId: string, timestamp: int, gachaType: string, gachaId: string, rarity: int}>, manualCount: int}>}
     *
     * @throws \InvalidArgumentException
     */
    private function decode(string $filePath): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \InvalidArgumentException('Backup file is missing or not readable.');
        }

        if ((int) filesize($filePath) > self::MAX_FILE_BYTES) {
            throw new \InvalidArgumentException(sprintf(
                'This file is too large for a Star Rail Station backup (max %d MB).',
                intdiv(self::MAX_FILE_BYTES, 1048576)
            ));
        }

        $hash = (string) md5_file($filePath);
        if ($this->lastDecoded !== null && $this->lastDecoded['hash'] === $hash) {
            return $this->lastDecoded['backup'];
        }

        $raw = (string) file_get_contents($filePath);
        if (!str_starts_with($raw, self::FILE_PREFIX)) {
            throw new \InvalidArgumentException('This is not a Star Rail Station backup: the file does not start with "srs".');
        }

        $json = $this->lzString->decompressFromUtf16(substr($raw, strlen(self::FILE_PREFIX)));
        if ($json === null) {
            throw new \InvalidArgumentException('The Star Rail Station backup could not be decompressed: the file is corrupt or truncated.');
        }

        try {
            $data = json_decode($json, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('The Star Rail Station backup does not contain valid JSON.');
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException('The Star Rail Station backup does not contain a JSON object.');
        }

        $version = $data['version'] ?? null;
        if ($version !== self::SUPPORTED_VERSION) {
            throw new \InvalidArgumentException(sprintf(
                'Unsupported Star Rail Station backup version "%s" (supported: %d).',
                is_scalar($version) ? (string) $version : get_debug_type($version),
                self::SUPPORTED_VERSION
            ));
        }

        $profiles = $data['profiles'] ?? null;
        if (!is_array($profiles) || $profiles === []) {
            throw new \InvalidArgumentException('The Star Rail Station backup has no profiles.');
        }

        $stores = $data['data']['stores'] ?? null;
        if (!is_array($stores)) {
            throw new \InvalidArgumentException('The Star Rail Station backup has no data stores.');
        }

        $active = $data['curAccountIdx'] ?? null;
        $backup = [
            'active' => is_scalar($active) ? (string) $active : null,
            'profiles' => [],
        ];

        foreach ($profiles as $mapKey => $profile) {
            if (!is_array($profile)) {
                throw new \InvalidArgumentException(sprintf('Profile "%s" of the Star Rail Station backup is not an object.', $mapKey));
            }

            $key = $profile['key'] ?? $mapKey;
            if (!is_scalar($key) || (string) $key === '') {
                throw new \InvalidArgumentException(sprintf('Profile "%s" of the Star Rail Station backup has no key.', $mapKey));
            }
            $key = (string) $key;

            $name = $profile['name'] ?? '';
            $name = is_string($name) ? trim($name) : '';

            $backup['profiles'][] = $this->decodeProfile($key, $name !== '' ? $name : sprintf('Profile %s', $key), $stores[$key . self::WARP_STORE_SUFFIX] ?? null);
        }

        $this->lastDecoded = ['hash' => $hash, 'backup' => $backup];

        return $backup;
    }

    /**
     * @return array{key: string, name: string, items: list<array{uid: string, itemId: string, timestamp: int, gachaType: string, gachaId: string, rarity: int}>, manualCount: int}
     *
     * @throws \InvalidArgumentException
     */
    private function decodeProfile(string $key, string $name, mixed $store): array
    {
        $decoded = ['key' => $key, 'name' => $name, 'items' => [], 'manualCount' => 0];

        // An old profile can have no warp store, or lack the lists of the newer warp types
        if ($store === null) {
            return $decoded;
        }
        if (!is_array($store)) {
            throw new \InvalidArgumentException(sprintf('The warp store of profile "%s" is not an object.', $name));
        }

        foreach ($store as $storeKey => $items) {
            if (!is_string($storeKey) || preg_match('/^items_(\d+)$/', $storeKey, $matches) !== 1) {
                continue;
            }
            $gachaType = $matches[1];

            if (!is_array($items) || !array_is_list($items)) {
                throw new \InvalidArgumentException(sprintf('"%s" of profile "%s" is not a list.', $storeKey, $name));
            }

            foreach ($items as $index => $item) {
                $where = sprintf('Warp #%d of "%s" in profile "%s"', $index + 1, $storeKey, $name);
                if (!is_array($item)) {
                    throw new \InvalidArgumentException(sprintf('%s is not an object.', $where));
                }

                $manual = $item['manual'] ?? false;
                if (!is_bool($manual)) {
                    throw new \InvalidArgumentException(sprintf('%s has an invalid "manual" flag.', $where));
                }
                if ($manual) {
                    $decoded['manualCount']++;
                    continue;
                }

                $uid = $item['uid'] ?? null;
                if (!$this->isDigits($uid)) {
                    throw new \InvalidArgumentException(sprintf('%s has an invalid "uid".', $where));
                }

                $itemId = $item['itemId'] ?? null;
                if (!$this->isDigits($itemId) || (int) $itemId <= 0) {
                    throw new \InvalidArgumentException(sprintf('%s has an invalid "itemId".', $where));
                }

                $timestamp = $item['timestamp'] ?? null;
                if (!is_int($timestamp) || $timestamp <= 0) {
                    throw new \InvalidArgumentException(sprintf('%s has an invalid "timestamp".', $where));
                }

                $itemGachaType = $item['gachaType'] ?? null;
                if (!$this->isDigits($itemGachaType) || (string) $itemGachaType !== $gachaType) {
                    throw new \InvalidArgumentException(sprintf('%s has a "gachaType" that does not match its list.', $where));
                }

                $gachaId = $item['gachaId'] ?? '';
                if ($gachaId !== '' && !$this->isDigits($gachaId)) {
                    throw new \InvalidArgumentException(sprintf('%s has an invalid "gachaId".', $where));
                }

                $rarity = $item['rarity'] ?? null;
                if (!is_int($rarity) || $rarity < 3 || $rarity > 5) {
                    throw new \InvalidArgumentException(sprintf('%s has an invalid "rarity".', $where));
                }

                $decoded['items'][] = [
                    'uid' => (string) $uid,
                    'itemId' => (string) $itemId,
                    'timestamp' => $timestamp,
                    'gachaType' => $gachaType,
                    'gachaId' => (string) $gachaId,
                    'rarity' => $rarity,
                ];
            }
        }

        return $decoded;
    }

    private function isDigits(mixed $value): bool
    {
        return (is_int($value) && $value >= 0) || (is_string($value) && $value !== '' && ctype_digit($value));
    }

    private function toUtcDateTime(int $timestampMs): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . intdiv($timestampMs, 1000));
    }

    /**
     * Pull records carry the import warnings: the warning goes on the first record without one of its own, or is
     * joined to the warning of the first record when they all have one.
     *
     * @param list<ImportedPullRecord> $records
     *
     * @return list<ImportedPullRecord>
     */
    private function attachWarning(array $records, string $warning): array
    {
        if ($records === []) {
            throw new \InvalidArgumentException('The chosen Star Rail Station profiles only hold warps added by hand, which have no HoYoverse pull id.');
        }

        $index = 0;
        foreach ($records as $candidate => $record) {
            if ($record->warning === null) {
                $index = $candidate;
                break;
            }
        }

        $record = $records[$index];
        $records[$index] = new ImportedPullRecord(
            pullId: $record->pullId,
            gachaType: $record->gachaType,
            itemType: $record->itemType,
            itemId: $record->itemId,
            name: $record->name,
            rarity: $record->rarity,
            pulledAt: $record->pulledAt,
            rawPayload: $record->rawPayload,
            isSyntheticId: $record->isSyntheticId,
            warning: $record->warning === null ? $warning : $warning . ' ' . $record->warning,
        );

        return $records;
    }
}
