<?php

namespace App\CoreBundle\Service\FileManager;

use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Extracts read-only metadata for the FileManager "Extra info" panel (`GET /meta`):
 * - images: native PHP (`getimagesize()` and `exif_read_data()` when ext-exif is loaded);
 * - video and audio: `ffprobe` run through `symfony/process`, skipped gracefully when unavailable or failing.
 *
 * Each returned entry has the shape `['label' => string, 'value' => string|list<string>]` with unique labels
 * (and unique items within array values, which the UI renders as tags).
 */
class FileMetadataReader
{
    public const int DEFAULT_TIMEOUT = 10;

    private string|false|null $resolvedFfprobe = null;

    public function __construct(
        private readonly string $ffprobePath = 'ffprobe',
        private readonly int $timeout = self::DEFAULT_TIMEOUT,
    ) {
    }

    public function isMediaProbeAvailable(): bool
    {
        return $this->resolveFfprobe() !== null;
    }

    /**
     * Feature flags advertised by `GET /info` under `features.meta`.
     *
     * @return array{audio: bool, image: bool, video: bool}
     */
    public function supportedTypes(): array
    {
        $media = $this->isMediaProbeAvailable();

        return [
            'audio' => $media,
            'image' => true,
            'video' => $media,
        ];
    }

    /**
     * @return list<array{label: string, value: string|list<string>}>
     */
    public function read(string $filePath, string $type): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return [];
        }

        return match ($type) {
            'image' => $this->readImage($filePath),
            'video' => $this->readVideo($filePath),
            'audio' => $this->readAudio($filePath),
            default => [],
        };
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function readImage(string $filePath): array
    {
        $size = @getimagesize($filePath);
        if (!is_array($size) || !isset($size[0], $size[1])) {
            return [];
        }

        $items = [
            ['label' => 'Width', 'value' => $size[0] . ' px'],
            ['label' => 'Height', 'value' => $size[1] . ' px'],
        ];

        if (isset($size['mime']) && is_string($size['mime']) && $size['mime'] !== '') {
            $items[] = ['label' => 'MIME type', 'value' => $size['mime']];
        }

        $imageType = $size[2] ?? null;
        if (
            function_exists('exif_read_data')
            && in_array($imageType, [IMAGETYPE_JPEG, IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM, IMAGETYPE_WEBP], true)
        ) {
            $exif = @exif_read_data($filePath, 'IFD0,EXIF', true);
            if (is_array($exif)) {
                $this->appendImageExif($items, $exif);
            }
        }

        return $items;
    }

    /**
     * @param list<array{label: string, value: string}> $items
     * @param array<string, mixed> $exif
     */
    private function appendImageExif(array &$items, array $exif): void
    {
        $ifd0 = is_array($exif['IFD0'] ?? null) ? $exif['IFD0'] : [];
        $exifSection = is_array($exif['EXIF'] ?? null) ? $exif['EXIF'] : [];

        $taken = $this->formatExifDate($exifSection['DateTimeOriginal'] ?? $ifd0['DateTime'] ?? null);
        if ($taken !== null) {
            $items[] = ['label' => 'Taken', 'value' => $taken];
        }

        $camera = $this->formatCamera($ifd0['Make'] ?? null, $ifd0['Model'] ?? null);
        if ($camera !== null) {
            $items[] = ['label' => 'Camera', 'value' => $camera];
        }

        $aperture = $this->formatAperture($exifSection['FNumber'] ?? null);
        if ($aperture !== null) {
            $items[] = ['label' => 'Aperture', 'value' => $aperture];
        }

        $exposure = $this->formatExposure($exifSection['ExposureTime'] ?? null);
        if ($exposure !== null) {
            $items[] = ['label' => 'Exposure', 'value' => $exposure];
        }

        $iso = $this->formatIso($exifSection['ISOSpeedRatings'] ?? null);
        if ($iso !== null) {
            $items[] = ['label' => 'ISO', 'value' => $iso];
        }

        $focalLength = $this->formatFocalLength($exifSection['FocalLength'] ?? null);
        if ($focalLength !== null) {
            $items[] = ['label' => 'Focal length', 'value' => $focalLength];
        }
    }

    /**
     * @return list<array{label: string, value: string|list<string>}>
     */
    private function readVideo(string $filePath): array
    {
        $data = $this->probe($filePath);
        if ($data === null) {
            return [];
        }

        $format = is_array($data['format'] ?? null) ? $data['format'] : [];
        $streams = is_array($data['streams'] ?? null) ? $data['streams'] : [];
        $tags = $this->normalizeTags($format['tags'] ?? null);

        $videoStream = null;
        $audioStreams = [];
        $subtitleStreams = [];
        foreach ($streams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $codecType = $stream['codec_type'] ?? null;
            if ($codecType === 'video' && $videoStream === null) {
                $disposition = is_array($stream['disposition'] ?? null) ? $stream['disposition'] : [];
                if (($disposition['attached_pic'] ?? 0) !== 1) {
                    $videoStream = $stream;
                }
            } elseif ($codecType === 'audio') {
                $audioStreams[] = $stream;
            } elseif ($codecType === 'subtitle') {
                $subtitleStreams[] = $stream;
            }
        }

        $items = [];

        $this->addIfPresent($items, 'Title', $tags['title'] ?? null);
        $this->addIfPresent($items, 'Duration', $this->formatDuration($format['duration'] ?? $videoStream['duration'] ?? null));

        if ($videoStream !== null) {
            $width = $videoStream['width'] ?? null;
            $height = $videoStream['height'] ?? null;
            if (is_numeric($width) && is_numeric($height) && (int) $width > 0 && (int) $height > 0) {
                $items[] = ['label' => 'Resolution', 'value' => sprintf('%d × %d', (int) $width, (int) $height)];
            }

            $this->addIfPresent($items, 'Video codec', $this->formatCodec($videoStream['codec_name'] ?? null));
            $this->addIfPresent($items, 'Frame rate', $this->formatFrameRate($videoStream['avg_frame_rate'] ?? null, $videoStream['r_frame_rate'] ?? null));
        }

        $this->addIfPresent($items, 'Bitrate', $this->formatBitrate($format['bit_rate'] ?? null));

        if ($audioStreams !== []) {
            $audioLabels = array_map($this->describeAudioStream(...), $audioStreams);
            $audioLabels = array_values(array_filter($audioLabels, static fn (?string $v): bool => $v !== null));
            if (count($audioLabels) === 1) {
                $items[] = ['label' => 'Audio', 'value' => $audioLabels[0]];
            } elseif (count($audioLabels) > 1) {
                $items[] = ['label' => 'Audio', 'value' => $this->ensureUniqueValues($audioLabels)];
            }
        }

        if ($subtitleStreams !== []) {
            $subLabels = array_map($this->describeSubtitleStream(...), $subtitleStreams);
            $subLabels = array_values(array_filter($subLabels, static fn (?string $v): bool => $v !== null));
            if ($subLabels !== []) {
                $items[] = ['label' => 'Subtitles', 'value' => $this->ensureUniqueValues($subLabels)];
            }
        }

        $this->addIfPresent($items, 'Artist', $tags['artist'] ?? $tags['album_artist'] ?? null);
        $this->addIfPresent($items, 'Genre', $tags['genre'] ?? null);
        $this->addIfPresent($items, 'Date', $this->formatTagDate($tags['date'] ?? $tags['creation_time'] ?? null));
        $this->addIfPresent($items, 'Comment', $tags['comment'] ?? $tags['description'] ?? null);

        return $items;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private function readAudio(string $filePath): array
    {
        $data = $this->probe($filePath);
        if ($data === null) {
            return [];
        }

        $format = is_array($data['format'] ?? null) ? $data['format'] : [];
        $streams = is_array($data['streams'] ?? null) ? $data['streams'] : [];

        $audioStream = null;
        foreach ($streams as $stream) {
            if (is_array($stream) && ($stream['codec_type'] ?? null) === 'audio') {
                $audioStream = $stream;
                break;
            }
        }

        // OGG/Opus store Vorbis comments on the audio stream; MP3/FLAC/M4A store them on format.
        $tags = array_merge(
            $this->normalizeTags($audioStream['tags'] ?? null),
            $this->normalizeTags($format['tags'] ?? null),
        );

        $items = [];

        $this->addIfPresent($items, 'Title', $tags['title'] ?? null);
        $this->addIfPresent($items, 'Artist', $tags['artist'] ?? $tags['album_artist'] ?? null);
        $this->addIfPresent($items, 'Album', $tags['album'] ?? null);
        $this->addIfPresent($items, 'Track', $tags['track'] ?? null);
        $this->addIfPresent($items, 'Date', $this->formatTagDate($tags['date'] ?? $tags['year'] ?? null));
        $this->addIfPresent($items, 'Genre', $tags['genre'] ?? null);
        $this->addIfPresent($items, 'Duration', $this->formatDuration($format['duration'] ?? $audioStream['duration'] ?? null));

        if ($audioStream !== null) {
            $this->addIfPresent($items, 'Audio codec', $this->formatCodec($audioStream['codec_name'] ?? null));
            $this->addIfPresent($items, 'Bitrate', $this->formatBitrate($format['bit_rate'] ?? $audioStream['bit_rate'] ?? null));
            $this->addIfPresent($items, 'Sample rate', $this->formatSampleRate($audioStream['sample_rate'] ?? null));
            $this->addIfPresent($items, 'Channels', $this->formatChannels($audioStream['channels'] ?? null, $audioStream['channel_layout'] ?? null));
        } else {
            $this->addIfPresent($items, 'Bitrate', $this->formatBitrate($format['bit_rate'] ?? null));
        }

        $this->addIfPresent($items, 'Comment', $tags['comment'] ?? $tags['description'] ?? null);

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function probe(string $filePath): ?array
    {
        $ffprobe = $this->resolveFfprobe();
        if ($ffprobe === null) {
            return null;
        }

        $resolvedPath = realpath($filePath) ?: $filePath;

        $process = new Process(
            [$ffprobe, '-v', 'quiet', '-print_format', 'json', '-show_format', '-show_streams', '-i', $resolvedPath],
            null,
            ['LC_ALL' => 'C.UTF-8'],
            null,
            $this->timeout,
        );

        try {
            $process->run();
        } catch (ProcessException) {
            return null;
        }

        if (!$process->isSuccessful()) {
            return null;
        }

        $decoded = json_decode($process->getOutput(), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function resolveFfprobe(): ?string
    {
        if ($this->resolvedFfprobe !== null) {
            return $this->resolvedFfprobe === false ? null : $this->resolvedFfprobe;
        }

        if ($this->ffprobePath === '') {
            $this->resolvedFfprobe = false;

            return null;
        }

        if (!str_contains($this->ffprobePath, '/')) {
            $found = (new ExecutableFinder())->find($this->ffprobePath);
            $this->resolvedFfprobe = $found ?? false;

            return $found;
        }

        if (is_file($this->ffprobePath) && is_executable($this->ffprobePath)) {
            $this->resolvedFfprobe = $this->ffprobePath;

            return $this->ffprobePath;
        }

        $this->resolvedFfprobe = false;

        return null;
    }

    /**
     * @param list<array{label: string, value: string|list<string>}> $items
     */
    private function addIfPresent(array &$items, string $label, ?string $value): void
    {
        if ($value === null) {
            return;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return;
        }
        $items[] = ['label' => $label, 'value' => $trimmed];
    }

    /**
     * @return array<string, string>
     */
    private function normalizeTags(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $normalized = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            $trimmed = trim((string) $value);
            if ($trimmed !== '') {
                $normalized[strtolower($key)] = $trimmed;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $stream
     */
    private function describeAudioStream(array $stream): ?string
    {
        $tags = $this->normalizeTags($stream['tags'] ?? null);
        $lang = $this->cleanLanguage($tags['language'] ?? null);
        $codec = $this->formatCodec($stream['codec_name'] ?? null);
        $channels = $this->formatChannels($stream['channels'] ?? null, $stream['channel_layout'] ?? null);

        $tech = implode(' ', array_filter([$codec, $channels], static fn (?string $v): bool => $v !== null));
        if ($lang !== null && $tech !== '') {
            return sprintf('%s (%s)', $lang, $tech);
        }

        return $lang ?? ($tech !== '' ? $tech : null);
    }

    /**
     * @param array<string, mixed> $stream
     */
    private function describeSubtitleStream(array $stream): ?string
    {
        $tags = $this->normalizeTags($stream['tags'] ?? null);
        $lang = $this->cleanLanguage($tags['language'] ?? null);
        $title = $tags['title'] ?? null;
        $codec = $this->formatCodec($stream['codec_name'] ?? null);

        if ($lang !== null && $title !== null && strcasecmp($lang, $title) !== 0) {
            return sprintf('%s — %s', $lang, $title);
        }

        $label = $title ?? $lang;
        if ($label !== null && $codec !== null) {
            return sprintf('%s (%s)', $label, $codec);
        }

        return $label ?? $codec;
    }

    private function cleanLanguage(?string $lang): ?string
    {
        if ($lang === null) {
            return null;
        }
        $lower = strtolower(trim($lang));
        if ($lower === '' || $lower === 'und') {
            return null;
        }

        return $lower;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function ensureUniqueValues(array $values): array
    {
        $counts = [];
        $unique = [];
        foreach ($values as $value) {
            $counts[$value] = ($counts[$value] ?? 0) + 1;
            $unique[] = $counts[$value] === 1 ? $value : sprintf('%s #%d', $value, $counts[$value]);
        }

        return $unique;
    }

    private function formatDuration(mixed $raw): ?string
    {
        if (!is_numeric($raw)) {
            return null;
        }
        $totalSeconds = (int) round((float) $raw);
        if ($totalSeconds <= 0) {
            return null;
        }

        $hours = intdiv($totalSeconds, 3600);
        $minutes = intdiv($totalSeconds % 3600, 60);
        $seconds = $totalSeconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $seconds);
        }

        return sprintf('%d:%02d', $minutes, $seconds);
    }

    private function formatCodec(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        return strtoupper(trim($raw));
    }

    private function formatFrameRate(mixed $avgFrameRate, mixed $rFrameRate): ?string
    {
        $fps = $this->parseRational($avgFrameRate) ?? $this->parseRational($rFrameRate);
        if ($fps === null || $fps <= 0.0 || $fps > 1000.0) {
            return null;
        }

        return $this->formatNumber($fps, 2) . ' fps';
    }

    private function formatBitrate(mixed $raw): ?string
    {
        if (!is_numeric($raw)) {
            return null;
        }
        $bps = (float) $raw;
        if ($bps <= 0.0) {
            return null;
        }
        if ($bps >= 1_000_000.0) {
            return $this->formatNumber($bps / 1_000_000.0, 2) . ' Mbps';
        }

        return (int) round($bps / 1000.0) . ' kbps';
    }

    private function formatSampleRate(mixed $raw): ?string
    {
        if (!is_numeric($raw)) {
            return null;
        }
        $hz = (float) $raw;
        if ($hz <= 0.0) {
            return null;
        }

        return $this->formatNumber($hz / 1000.0, 1) . ' kHz';
    }

    private function formatChannels(mixed $channels, mixed $layout): ?string
    {
        if (is_string($layout) && trim($layout) !== '') {
            $normalized = strtolower(trim($layout));

            return match ($normalized) {
                'mono' => 'Mono',
                'stereo' => 'Stereo',
                default => preg_replace('/\(side\)$/', '', $normalized) ?: $normalized,
            };
        }

        if (!is_numeric($channels) || (int) $channels <= 0) {
            return null;
        }

        return match ((int) $channels) {
            1 => 'Mono',
            2 => 'Stereo',
            default => ((int) $channels) . ' ch',
        };
    }

    private function formatTagDate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        return $trimmed;
    }

    private function formatExifDate(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $trimmed = trim($raw);
        if (preg_match('/^(\d{4}):(\d{2}):(\d{2})(.*)$/', $trimmed, $matches) === 1) {
            return sprintf('%s-%s-%s%s', $matches[1], $matches[2], $matches[3], $matches[4]);
        }

        return $trimmed;
    }

    private function formatCamera(mixed $make, mixed $model): ?string
    {
        $makeStr = is_string($make) ? trim($make) : '';
        $modelStr = is_string($model) ? trim($model) : '';

        if ($makeStr === '' && $modelStr === '') {
            return null;
        }
        if ($makeStr === '') {
            return $modelStr;
        }
        if ($modelStr === '') {
            return $makeStr;
        }
        if (stripos($modelStr, $makeStr) === 0) {
            return $modelStr;
        }

        return $makeStr . ' ' . $modelStr;
    }

    private function formatAperture(mixed $raw): ?string
    {
        $value = $this->parseRational($raw);
        if ($value === null || $value <= 0.0) {
            return null;
        }

        return 'f/' . $this->formatNumber($value, 1);
    }

    private function formatExposure(mixed $raw): ?string
    {
        $value = $this->parseRational($raw);
        if ($value === null || $value <= 0.0) {
            return null;
        }
        if ($value >= 1.0) {
            return $this->formatNumber($value, 1) . ' s';
        }
        $denominator = (int) round(1.0 / $value);
        if ($denominator >= 2) {
            return sprintf('1/%d s', $denominator);
        }

        return $this->formatNumber($value, 2) . ' s';
    }

    private function formatIso(mixed $raw): ?string
    {
        if (is_array($raw)) {
            $raw = reset($raw);
        }
        if (!is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }

        return (string) (int) $raw;
    }

    private function formatFocalLength(mixed $raw): ?string
    {
        $value = $this->parseRational($raw);
        if ($value === null || $value <= 0.0) {
            return null;
        }

        return $this->formatNumber($value, 1) . ' mm';
    }

    private function parseRational(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (str_contains($trimmed, '/')) {
            $parts = explode('/', $trimmed, 2);
            if (!is_numeric($parts[0]) || !is_numeric($parts[1])) {
                return null;
            }
            $denominator = (float) $parts[1];
            if ($denominator == 0.0) {
                return null;
            }

            return (float) $parts[0] / $denominator;
        }

        return is_numeric($trimmed) ? (float) $trimmed : null;
    }

    private function formatNumber(float $value, int $decimals): string
    {
        $formatted = number_format($value, $decimals, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }
}
