<?php

namespace App\ElementagamesBundle\Service\Pull\Importer;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Pull\ImportedPullBanner;
use App\ElementagamesBundle\Model\Pull\ImportedPullRecord;
use App\ElementagamesBundle\Model\Pull\PullBackupImporterInterface;
use App\ElementagamesBundle\Model\Pull\PullFileInspection;
use App\ElementagamesBundle\Service\SilverPalaceService;

/**
 * Importer of silver-palace-exporter files (https://github.com/an2nin/silver-palace-exporter, format_version 2): one
 * file per role, "SilverPalace_<role_id>.json", holding every banner.
 *
 * The PowerShell export script of this site (resources/scripts/export_silver_palace_pulls.ps1, served by
 * PublicPowershellScriptController) writes the same format with "exporter": "websitevaldi-powershell"; its records keep
 * their exporter version with a "ps-" prefix, so the rows it wrote can be told apart.
 *
 * Header: game ("silver_palace"), exporter ("silver-palace-exporter"), exporter_version, format_version, updated_at,
 * region, world_id, role_id, lang, banners. Banners are keyed by pool id ("1001", "4001", "unknown"...) with name,
 * updated_at, last_download_complete, count and records. Records are the game server's rows, newest first: item_type_name,
 * item_name, level (0-4), pool_type_name, date ("Y-m-d H:i:s", server clock, no offset); extra keys are ignored but
 * kept in the raw payload. There is no record id and every pull of a 10-pull shares one date, so each record gets its
 * position among the records of its second (0 = the most recent, the first one listed). A record without a readable
 * name or level is left out but keeps its slot; a banner with a record without a readable date, or not sorted newest
 * first, is not imported at all (positions could not be trusted).
 *
 * The format is implemented from the exporter's description: no real file has been checked yet.
 */
class SilverPalaceHistoryExportImporter implements PullBackupImporterInterface
{
    public const string EXPORTER = 'silver-palace-exporter';
    /** Exporter name written by this site's PowerShell script */
    public const string POWERSHELL_EXPORTER = 'websitevaldi-powershell';
    private const string POWERSHELL_VERSION_PREFIX = 'ps-';
    public const string GAME = 'silver_palace';
    public const int FORMAT_VERSION = 2;
    /** Pool ids the game uses: numbers, or "unknown" when the exporter could not tell the banner */
    private const string POOL_ID_PATTERN = '/^(?:\d{1,10}|unknown)$/D';
    /** A 10-pull shares one second; far more records in one second is not a game history (and overflows the position) */
    private const int MAX_RECORDS_PER_SECOND = 100;

    private const int MAX_NAME_LENGTH = 128;
    private const int MAX_TYPE_LENGTH = 64;
    private const int MAX_VERSION_LENGTH = 16;

    public function __construct(
        private readonly SilverPalaceService $game,
    ) {
    }

    public static function getKey(): string
    {
        return 'silver_palace_exporter';
    }

    public function getLabel(): string
    {
        return 'silver-palace-exporter (JSON)';
    }

    public function getDescription(): string
    {
        return 'Export your Revelation history with silver-palace-exporter (https://github.com/an2nin/silver-palace-exporter), or with this site\'s script (Import via PowerShell), and upload its SilverPalace_<role id>.json file: every banner of the file is imported. The game keeps about 6 months of history, so export again every few months; importing the same file twice changes nothing.';
    }

    public function getAcceptedExtensions(): array
    {
        return ['.json'];
    }

    public static function getSupportedGameServices(): array
    {
        return [SilverPalaceService::class];
    }

    public function getMaxFiles(): int
    {
        return 1;
    }

    public function inspect(string $filePath): PullFileInspection
    {
        return $this->inspectData($this->readFile($filePath));
    }

    public function parse(ElementagamesGameProfile $profile, string $filePath): array
    {
        $data = $this->readFile($filePath);
        $inspection = $this->inspectData($data);
        $mismatch = $inspection->getProfileMismatch($profile->getGameUid(), $profile->getServerId());
        if ($mismatch !== null) {
            throw new \InvalidArgumentException($mismatch);
        }

        $banners = [];
        foreach ($data['banners'] as $poolId => $banner) {
            $banners[] = $this->parseBanner((string) $poolId, $banner, $inspection->exporterVersion);
        }

        return $banners;
    }

    /**
     * Decodes the file and checks its header (format, version, banners).
     *
     * @return array<string, mixed>
     */
    private function readFile(string $filePath): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new \InvalidArgumentException('Export file is missing or not readable.');
        }

        try {
            $data = json_decode((string) file_get_contents($filePath), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(sprintf('Invalid JSON: %s', $e->getMessage()));
        }

        if (!is_array($data) || (!in_array($data['exporter'] ?? null, [self::EXPORTER, self::POWERSHELL_EXPORTER], true) && ($data['game'] ?? null) !== self::GAME)) {
            throw new \InvalidArgumentException(sprintf('This is not a silver-palace-exporter file (expected "exporter": "%s").', self::EXPORTER));
        }
        if (array_key_exists('game', $data) && $data['game'] !== self::GAME) {
            throw new \InvalidArgumentException(sprintf('This export is not a Silver Palace history ("game": "%s").', is_scalar($data['game']) ? (string) $data['game'] : '?'));
        }

        $formatVersion = $data['format_version'] ?? null;
        if ($formatVersion === null) {
            throw new \InvalidArgumentException(sprintf('This silver-palace-exporter file has no format version: only version %d is supported.', self::FORMAT_VERSION));
        }
        if (!(is_int($formatVersion) || (is_string($formatVersion) && ctype_digit($formatVersion))) || (int) $formatVersion !== self::FORMAT_VERSION) {
            throw new \InvalidArgumentException(sprintf(
                'Unsupported silver-palace-exporter format version "%s": only version %d is supported.',
                is_scalar($formatVersion) ? (string) $formatVersion : '?',
                self::FORMAT_VERSION,
            ));
        }

        if (!is_array($data['banners'] ?? null) || $data['banners'] === []) {
            throw new \InvalidArgumentException('No banners found in this export.');
        }
        // Banners are keyed by pool id: a list would turn its indexes into pool ids
        if (array_is_list($data['banners'])) {
            throw new \InvalidArgumentException('Malformed export: "banners" must be keyed by pool id.');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function inspectData(array $data): PullFileInspection
    {
        $banners = [];
        foreach ($data['banners'] as $poolId => $banner) {
            $poolId = (string) $poolId;
            $records = is_array($banner) && is_array($banner['records'] ?? null) ? $banner['records'] : [];
            $banners[$poolId] = [
                'pool_id' => $poolId,
                'name' => $this->bannerName($poolId, is_array($banner) ? $banner : []),
                'count' => count($records),
                'complete' => is_array($banner) && self::isComplete($banner),
            ];
        }

        $version = is_string($data['exporter_version'] ?? null) && trim($data['exporter_version']) !== ''
            ? trim($data['exporter_version'])
            : 'unknown';
        if (($data['exporter'] ?? null) === self::POWERSHELL_EXPORTER) {
            $version = self::POWERSHELL_VERSION_PREFIX . $version;
        }
        $version = mb_substr($version, 0, self::MAX_VERSION_LENGTH);

        return new PullFileInspection(
            gameUid: self::stringOrNull($data['role_id'] ?? null),
            worldId: self::stringOrNull($data['world_id'] ?? null),
            exporterVersion: $version,
            banners: $banners,
        );
    }

    private function parseBanner(string $poolId, mixed $banner, string $version): ImportedPullBanner
    {
        // Pool ids are numbers ("1001") or "unknown": anything else would not fit the pool column, or would share an
        // identity with another spelling of the same pool (the column compares case-insensitively)
        if (preg_match(self::POOL_ID_PATTERN, $poolId) !== 1) {
            return new ImportedPullBanner(mb_substr($poolId, 0, 32), sprintf('Banner %s', mb_substr($poolId, 0, 32)), false, 0, error: 'Malformed banner: its pool id is not a game pool id.');
        }
        $name = $this->bannerName($poolId, is_array($banner) ? $banner : []);
        if (!is_array($banner) || !is_array($banner['records'] ?? null) || !array_is_list($banner['records'])) {
            return new ImportedPullBanner($poolId, $name, false, 0, error: 'Malformed banner: its records are not a list.');
        }

        $rawRecords = $banner['records'];
        $complete = self::isComplete($banner);
        $warnings = [];
        if (!($banner['last_download_complete'] ?? false)) {
            $warnings[] = sprintf('%s: the exporter did not finish downloading this banner, so its records were added and no stored pull was removed.', $name);
        } elseif (!$complete) {
            $warnings[] = sprintf('%s: the file holds %d records but announces %s, so it is handled as an incomplete download.', $name, count($rawRecords), is_scalar($banner['count'] ?? null) ? (string) $banner['count'] : '?');
        }

        $records = [];
        $malformed = 0;
        $positions = [];
        $previousDate = null;
        foreach (array_values($rawRecords) as $index => $raw) {
            $date = is_array($raw) ? self::readDate($raw['date'] ?? null) : null;
            if ($date === null) {
                // Without a date the record cannot hold its slot in its second: the next records of that second would
                // take the positions of others, and the file would rewrite stored rows with the wrong items
                return new ImportedPullBanner($poolId, $name, false, count($rawRecords), error: sprintf(
                    'Record #%d has no readable date: nothing of this banner was imported.',
                    $index + 1,
                ));
            }
            if ($previousDate !== null && strcmp($date, $previousDate) > 0) {
                return new ImportedPullBanner($poolId, $name, false, count($rawRecords), error: sprintf(
                    'The records are not sorted newest first (%s comes after %s): nothing of this banner was imported.',
                    $date,
                    $previousDate,
                ));
            }
            $previousDate = $date;
            // Counted before the other checks: a record left out keeps its slot, so the next ones keep their position
            $positions[$date] = ($positions[$date] ?? -1) + 1;
            if ($positions[$date] >= self::MAX_RECORDS_PER_SECOND) {
                return new ImportedPullBanner($poolId, $name, false, count($rawRecords), error: sprintf(
                    'More than %d records share the second %s: nothing of this banner was imported.',
                    self::MAX_RECORDS_PER_SECOND,
                    $date,
                ));
            }

            $itemName = is_string($raw['item_name'] ?? null) ? trim($raw['item_name']) : '';
            $level = self::readLevel($raw['level'] ?? null);
            $rarity = $level !== null ? SilverPalaceService::rarityForLevel($level) : null;
            if ($itemName === '' || $level === null || $rarity === null) {
                $malformed++;
                continue;
            }

            $itemType = is_string($raw['item_type_name'] ?? null) && trim($raw['item_type_name']) !== '' ? trim($raw['item_type_name']) : null;
            $poolTypeName = is_string($raw['pool_type_name'] ?? null) && trim($raw['pool_type_name']) !== '' ? trim($raw['pool_type_name']) : null;

            $records[] = new ImportedPullRecord(
                poolId: $poolId,
                bannerName: self::truncate($poolTypeName ?? self::stringOrNull($banner['name'] ?? null), self::MAX_NAME_LENGTH),
                pulledAt: $date,
                groupPosition: $positions[$date],
                itemName: (string) self::truncate($itemName, self::MAX_NAME_LENGTH),
                itemType: self::truncate($itemType, self::MAX_TYPE_LENGTH),
                level: $level,
                rarity: $rarity,
                isUp: SilverPalaceService::isUpForLevel($level),
                exporterVersion: $version,
                rawPayload: $raw,
            );
        }

        if ($malformed > 0) {
            $warnings[] = sprintf('%s: %d record(s) could not be read and were left out, so no stored pull of this banner was removed.', $name, $malformed);
        }

        return new ImportedPullBanner($poolId, $name, $complete, count($rawRecords), $records, $malformed, null, $warnings);
    }

    /**
     * Display name of a banner: the configured one for a known pool, else the banner name of the file, else the
     * pool_type_name of its first record.
     *
     * @param array<string, mixed> $banner
     */
    private function bannerName(string $poolId, array $banner): string
    {
        $name = self::stringOrNull($banner['name'] ?? null);
        if ($name === null && is_array($banner['records'] ?? null)) {
            $first = reset($banner['records']);
            $name = is_array($first) ? self::stringOrNull($first['pool_type_name'] ?? null) : null;
        }

        return $this->game->getBannerGroup($poolId, $name)['name'];
    }

    /**
     * A download is complete when the exporter says so and the announced count (if any) matches the records.
     *
     * @param array<string, mixed> $banner
     */
    private static function isComplete(array $banner): bool
    {
        if (($banner['last_download_complete'] ?? false) !== true) {
            return false;
        }
        $count = $banner['count'] ?? null;

        return $count === null || (is_int($count) && $count === count((array) ($banner['records'] ?? [])));
    }

    /**
     * "Y-m-d H:i:s" of a real date, else null.
     */
    private static function readDate(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) !== 1) {
            return null;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        // The game came out in 2026: years far outside its life are not dates of a pull (and MySQL refuses some)
        $year = $parsed !== false ? (int) $parsed->format('Y') : 0;

        return $parsed !== false && $parsed->format('Y-m-d H:i:s') === $value && $year >= 2000 && $year <= 2099 ? $value : null;
    }

    private static function readLevel(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function truncate(?string $value, int $length): ?string
    {
        return $value !== null ? mb_substr($value, 0, $length) : null;
    }
}
