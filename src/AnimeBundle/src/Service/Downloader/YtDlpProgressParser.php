<?php

namespace App\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Model\DownloadProgress;

/**
 * Reads the progress lines of yt-dlp from its raw output (see the bundle README, "Live downloads").
 *
 * The yt-dlp wrapper (norkunas/youtube-dl-php) has its own progress expression, which wants the size right after
 * "~": yt-dlp right-aligns an estimated size ("of ~ 350.00MiB … (frag 10/80)"), so the lines of fragmented (HLS)
 * downloads never matched and gave no progress at all. This parser reads every format yt-dlp prints (see
 * yt_dlp/downloader/common.py, report_progress()):
 * - "[download]  42.0% of  350.00MiB at  2.00MiB/s ETA 01:23"                    (direct download)
 * - "[download]  42.0% of ~ 350.00MiB at  2.00MiB/s ETA 01:23 (frag 10/80)"      (fragmented, estimated size)
 * - "[download]   N/A% of ~       N/A at  Unknown B/s ETA Unknown (frag 0/80)"  (nothing known yet)
 * - "[download]   12.34MiB at  1.20MiB/s (00:00:10)"                              (size unknown)
 * - "[download]  42.0% at  2.00MiB/s ETA 01:23"                                  (percentage only)
 * - "[download] 100% of  350.00MiB in 00:04:15 at 1.37MiB/s"                      (finished)
 * Without a percentage but with fragments, the percentage is fragment / count.
 *
 * The output arrives in chunks, not lines, and yt-dlp may separate its updates with "\r": the parser keeps the end of
 * a chunk until the line is complete. One parser per download.
 */
class YtDlpProgressParser
{
    /** A line longer than this is not a progress line: the rest of it is dropped */
    private const int MAX_LINE = 4096;

    private const string SIZE = '\d+(?:\.\d+)?\s*[KMGTP]?i?B';

    private string $buffer = '';

    /**
     * @return list<DownloadProgress> the progress lines completed by $chunk
     */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $lines = preg_split('/[\r\n]/', $this->buffer);
        $this->buffer = (string) array_pop($lines);
        if (strlen($this->buffer) > self::MAX_LINE) {
            $this->buffer = '';
        }

        $progress = [];
        foreach ($lines as $line) {
            $parsed = self::parseLine($line);
            if ($parsed !== null) {
                $progress[] = $parsed;
            }
        }

        return $progress;
    }

    public static function parseLine(string $line): ?DownloadProgress
    {
        $line = trim($line);
        if (!str_starts_with($line, '[download]')) {
            return null;
        }
        $size = self::SIZE;
        $speed = '(?:\s+at\s+(?<speed>' . $size . '/s|Unknown B/s|Unknown speed))?';
        $eta = '(?:\s+ETA\s+(?<eta>[\d:]+|Unknown(?: ETA)?))?';
        $fragments = '(?:\s+\(frag\s+(?<fragment>\d+)(?:/(?<fragments>\d+))?\))?';

        // Finished: "100% of 350.00MiB in 00:04:15 at 1.37MiB/s"
        if (preg_match('#^\[download\]\s+100(?:\.0)?%(?:\s+of\s+~?\s*(?<total>' . $size . '))?\s+in\s+(?<elapsed>[\d:]+)' . $speed . '#', $line, $m)) {
            return new DownloadProgress(100.0, self::value($m, 'total'), false, null, self::speed($m), null, null, null, true, self::value($m, 'elapsed'));
        }

        // Percentage (or N/A), with or without a total
        if (preg_match('#^\[download\]\s+(?<percent>\d+(?:\.\d+)?|N/A)%(?:\s+of\s+(?<estimated>~)?\s*(?<total>' . $size . '|N/A))?' . $speed . $eta . $fragments . '#', $line, $m)) {
            $percent = $m['percent'] === 'N/A' ? null : (float) $m['percent'];
            $fragment = self::int($m, 'fragment');
            $count = self::int($m, 'fragments');
            if ($percent === null && $fragment !== null && $count) {
                $percent = round(100 * $fragment / $count, 1);
            }
            $total = self::value($m, 'total');

            return new DownloadProgress(
                $percent,
                $total === 'N/A' ? null : $total,
                ($m['estimated'] ?? '') === '~',
                null,
                self::speed($m),
                self::eta($m),
                $fragment,
                $count,
            );
        }

        // Only the size downloaded so far: "12.34MiB at 1.20MiB/s (00:00:10)"
        if (preg_match('#^\[download\]\s+(?<downloaded>' . $size . ')' . $speed . '(?:\s+\((?<elapsed>[\d:]+)\))?' . $fragments . '#', $line, $m)) {
            $fragment = self::int($m, 'fragment');
            $count = self::int($m, 'fragments');

            return new DownloadProgress(
                $fragment !== null && $count ? round(100 * $fragment / $count, 1) : null,
                null,
                false,
                self::value($m, 'downloaded'),
                self::speed($m),
                null,
                $fragment,
                $count,
            );
        }

        return null;
    }

    private static function value(array $matches, string $name): ?string
    {
        $value = trim($matches[$name] ?? '');

        return $value === '' ? null : $value;
    }

    private static function int(array $matches, string $name): ?int
    {
        $value = self::value($matches, $name);

        return $value === null ? null : (int) $value;
    }

    private static function speed(array $matches): ?string
    {
        $speed = self::value($matches, 'speed');

        return $speed === null || str_starts_with($speed, 'Unknown') ? null : str_replace(' ', '', $speed);
    }

    private static function eta(array $matches): ?string
    {
        $eta = self::value($matches, 'eta');

        return $eta === null || str_starts_with($eta, 'Unknown') ? null : $eta;
    }
}
