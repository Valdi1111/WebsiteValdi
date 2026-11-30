<?php

namespace App\KurogamesBundle\Service\Pull\Importer;

use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\KurogamesBundle\Model\Pull\PullBackupImporterInterface;
use App\KurogamesBundle\Model\Pull\PullFileInspection;
use App\KurogamesBundle\Service\Pull\WwConveneBanners;
use App\KurogamesBundle\Service\WutheringWavesService;

/**
 * wuwatracker.com export (Settings > Data > "Export Pull History"), format version 0.0.x:
 * {siteVersion, version, date, playerId, pulls: [{cardPoolType, resourceId, qualityLevel, name, time, isSorted, group}]}.
 *
 * The export holds everything the user imported there over time, pulls older than the 6-month window of the game
 * included. Mapping to the identity of the convene record API (verified on real exports against the API):
 * - "time" is UTC: the server wall clock is that instant in the fixed-offset timezone of the profile's region;
 * - "group" numbers the records sharing a time from N (the most recent one) down to 1: the position in the second
 *   is N - group, 0 being the most recent record as in the API.
 */
class WuwatrackerExportImporter implements PullBackupImporterInterface
{
    private const int MAX_FILE_BYTES = 26214400;
    private const string VERSION_PATTERN = '/^0\.0\.\d+$/';

    public function __construct(
        private readonly WutheringWavesService $gameService,
    ) {
    }

    public static function getKey(): string
    {
        return 'wuwatracker';
    }

    public function getLabel(): string
    {
        return 'wuwatracker.com';
    }

    public function getDescription(): string
    {
        return 'Export of wuwatracker.com (Settings > Data > Export Pull History). It also brings back the pulls older than the six months the game keeps.';
    }

    public function getAcceptedExtensions(): array
    {
        return ['.json'];
    }

    public static function getSupportedGameServices(): array
    {
        return [WutheringWavesService::class];
    }

    public function inspect(string $filePath): PullFileInspection
    {
        $export = self::read($filePath);

        $banners = [];
        foreach ($export['pulls'] as $pull) {
            $type = self::intOf($pull, 'cardPoolType');
            $banners[(string) $type] ??= ['name' => WwConveneBanners::getName($type), 'count' => 0];
            ++$banners[(string) $type]['count'];
        }
        ksort($banners, \SORT_NUMERIC);

        return new PullFileInspection($export['playerId'], $export['version'], $banners);
    }

    public function parse(KurogamesGameProfile $profile, string $filePath): array
    {
        $export = self::read($filePath);
        if ($export['playerId'] !== (string) $profile->getGameUid()) {
            throw new \InvalidArgumentException(\sprintf('This export belongs to another player (UID %s).', $export['playerId']));
        }

        $timezone = WwConveneBanners::findServerTimezone($this->gameService, $profile)
            ?? throw new \InvalidArgumentException('The server region of this profile is unknown: its pulls cannot be dated.');

        // First pass: server wall clock of each pull and size of each (type, second) batch
        $pulls = [];
        $batchSizes = [];
        foreach ($export['pulls'] as $pull) {
            $type = self::intOf($pull, 'cardPoolType');
            $pulledAt = self::toServerWallClock($pull['time'] ?? null, $timezone);
            $batch = $type.'|'.$pulledAt;
            $batchSizes[$batch] = ($batchSizes[$batch] ?? 0) + 1;
            $pulls[] = [$type, $pulledAt, $batch, $pull];
        }

        $records = [];
        $seen = [];
        foreach ($pulls as [$type, $pulledAt, $batch, $pull]) {
            $group = self::intOf($pull, 'group');
            $position = $batchSizes[$batch] - $group;
            if ($group < 1 || $position < 0 || isset($seen[$batch.'|'.$position])) {
                throw new \InvalidArgumentException(\sprintf('The export numbers the pulls of %s inconsistently: it cannot be imported.', $pulledAt));
            }
            $seen[$batch.'|'.$position] = true;

            $resourceId = self::intOf($pull, 'resourceId');
            $records[] = new ConveneRecord(
                cardPoolType: $type,
                pulledAt: $pulledAt,
                groupPosition: $position,
                resourceId: $resourceId,
                resourceType: self::guessResourceType($resourceId),
                name: \is_string($pull['name'] ?? null) ? trim($pull['name']) : '',
                rarity: self::intOf($pull, 'qualityLevel'),
                source: KurogamesPull::SOURCE_WUWATRACKER,
            );
        }

        // Newest first, the most recent record of a second first: the order of the convene record API
        usort($records, static fn (ConveneRecord $a, ConveneRecord $b): int => [$a->cardPoolType, $b->pulledAt, $a->groupPosition] <=> [$b->cardPoolType, $a->pulledAt, $b->groupPosition]);

        return $records;
    }

    /**
     * The export has no resource type: weapon ids have eight digits (21...), resonator ids four. The catalog
     * overrides this guess when it knows the item.
     */
    public static function guessResourceType(int $resourceId): string
    {
        return match (true) {
            $resourceId >= 10_000_000 => KurogamesPull::RESOURCE_TYPE_WEAPON,
            $resourceId > 0 && $resourceId < 10_000 => KurogamesPull::RESOURCE_TYPE_RESONATOR,
            default => KurogamesPull::RESOURCE_TYPE_UNKNOWN,
        };
    }

    /**
     * @return array{playerId: string, version: string, pulls: list<array<string, mixed>>}
     *
     * @throws \InvalidArgumentException
     */
    private static function read(string $filePath): array
    {
        $size = @filesize($filePath);
        if (false === $size || $size > self::MAX_FILE_BYTES) {
            throw new \InvalidArgumentException('The file is missing or too large.');
        }

        try {
            $export = json_decode((string) file_get_contents($filePath), true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('This is not a JSON file.');
        }

        $version = \is_array($export) && \is_string($export['version'] ?? null) ? $export['version'] : '';
        $playerId = \is_array($export) && \is_scalar($export['playerId'] ?? null) ? trim((string) $export['playerId']) : '';
        if (!\is_array($export) || !\is_array($export['pulls'] ?? null) || !array_is_list($export['pulls']) || !ctype_digit($playerId)) {
            throw new \InvalidArgumentException('This is not a wuwatracker.com pull history export.');
        }
        if (1 !== preg_match(self::VERSION_PATTERN, $version)) {
            throw new \InvalidArgumentException(\sprintf('Unsupported wuwatracker.com export version "%s".', mb_substr($version, 0, 16)));
        }
        foreach ($export['pulls'] as $pull) {
            if (!\is_array($pull) || !WwConveneBanners::isType(self::intOf($pull, 'cardPoolType'))) {
                throw new \InvalidArgumentException('The export holds a pull of an unknown banner type: it cannot be imported.');
            }
        }

        return ['playerId' => $playerId, 'version' => $version, 'pulls' => $export['pulls']];
    }

    /**
     * @param array<array-key, mixed> $pull
     *
     * @throws \InvalidArgumentException when the field is not an integer
     */
    private static function intOf(array $pull, string $field): int
    {
        $value = $pull[$field] ?? null;
        if (\is_int($value) || (\is_string($value) && 1 === preg_match('/^\d{1,9}$/', $value))) {
            return (int) $value;
        }

        throw new \InvalidArgumentException(\sprintf('The export holds a pull without a valid "%s": it cannot be imported.', $field));
    }

    /**
     * @throws \InvalidArgumentException when the time is not an ISO-8601 date with an offset
     */
    private static function toServerWallClock(mixed $time, \DateTimeZone $timezone): string
    {
        $date = \is_string($time) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $time)
            ? date_create_immutable($time)
            : false;
        if (false === $date) {
            throw new \InvalidArgumentException('The export holds a pull without a valid time: it cannot be imported.');
        }

        return $date->setTimezone($timezone)->format('Y-m-d H:i:s');
    }
}
