<?php

namespace App\Tests\ElementagamesBundle\Fixtures;

/**
 * silver-palace-exporter files (format_version 2) written from the exporter's description: no real file was available
 * when the importer was written. Records are listed newest first, as the exporter does.
 */
final class SilverPalaceExportFixture
{
    public const string ROLE_ID = '978000123456';
    public const string WORLD_ID = '978';

    /**
     * One game row as the server sends it (passed through unchanged by the exporter).
     *
     * @param array<string, mixed> $extra Keys added to (or replacing those of) the row
     * @return array<string, mixed>
     */
    public static function record(string $date, string $itemName, int $level = 0, string $poolTypeName = 'Standard Repertoire', string $itemType = 'Character', array $extra = []): array
    {
        return array_replace([
            'item_type_name' => $itemType,
            'item_name' => $itemName,
            'level' => $level,
            'pool_type_name' => $poolTypeName,
            'date' => $date,
        ], $extra);
    }

    /**
     * A 10-pull: ten rows sharing one date, the first one listed being the most recent.
     *
     * @param array<int, int> $levels Level by index in the pull (default 0)
     * @return list<array<string, mixed>>
     */
    public static function tenPull(string $date, string $prefix, array $levels = [], string $poolTypeName = 'Standard Repertoire'): array
    {
        $records = [];
        for ($i = 0; $i < 10; $i++) {
            $records[] = self::record($date, sprintf('%s %d', $prefix, $i), $levels[$i] ?? 0, $poolTypeName);
        }

        return $records;
    }

    /**
     * @param list<mixed> $records Newest first
     * @return array<string, mixed>
     */
    public static function banner(array $records, ?string $name = 'Standard Repertoire', bool $complete = true, ?int $count = null): array
    {
        return [
            'name' => $name,
            'updated_at' => '2026-12-14T04:05:57+00:00',
            'last_download_complete' => $complete,
            'count' => $count ?? count($records),
            'records' => $records,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $banners By pool id
     * @param array<string, mixed>                $header  Header keys replacing the defaults (null values are kept)
     * @return array<string, mixed>
     */
    public static function export(array $banners, array $header = []): array
    {
        ksort($banners, SORT_STRING);

        return array_replace([
            'game' => 'silver_palace',
            'exporter' => 'silver-palace-exporter',
            'exporter_version' => '0.2.0',
            'format_version' => 2,
            'updated_at' => '2026-12-14T04:05:57+00:00',
            'region' => 'europe',
            'world_id' => self::WORLD_ID,
            'role_id' => self::ROLE_ID,
            'lang' => 'c_en',
            'banners' => $banners,
        ], $header);
    }

    /**
     * Writes an export (an array, encoded as the exporter does, or raw content) and returns its path.
     *
     * @param array<string, mixed>|string $export
     */
    public static function write(string $directory, array|string $export, string $name = 'SilverPalace_978000123456.json'): string
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $path = $directory . '/' . bin2hex(random_bytes(4)) . '_' . $name;
        file_put_contents($path, is_string($export) ? $export : json_encode($export, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $path;
    }

    public static function removeDirectory(string $directory): void
    {
        foreach (is_dir($directory) ? scandir($directory) ?: [] : [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir("$directory/$entry") ? self::removeDirectory("$directory/$entry") : @unlink("$directory/$entry");
        }
        @rmdir($directory);
    }
}
