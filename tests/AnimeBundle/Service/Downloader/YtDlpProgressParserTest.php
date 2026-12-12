<?php

namespace App\Tests\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Model\DownloadProgress;
use App\AnimeBundle\Service\Downloader\YtDlpProgressParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The progress lines of yt-dlp (formats of yt_dlp/downloader/common.py, report_progress()), the fragmented ones
 * included: the wrapper's own expression never read those.
 */
class YtDlpProgressParserTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function lines(): iterable
    {
        yield 'direct download' => ['[download]  12.3% of  361.92MiB at    1.42MiB/s ETA 00:02', ['percent' => 12.3, 'total' => '361.92MiB', 'estimated' => false, 'speed' => '1.42MiB/s', 'eta' => '00:02']];
        yield 'fragmented, estimated size' => ['[download]  42.0% of ~ 350.00MiB at    2.00MiB/s ETA 01:23 (frag 10/80)', ['percent' => 42.0, 'total' => '350.00MiB', 'estimated' => true, 'eta' => '01:23', 'fragment' => 10, 'fragments' => 80]];
        yield 'fragmented, GiB and hours' => ['[download]  12.3% of ~   1.20GiB at    2.00MiB/s ETA 1:01:23 (frag 10/80)', ['total' => '1.20GiB', 'eta' => '1:01:23']];
        yield 'nothing known but the fragments' => ['[download]   N/A% of ~       N/A at  Unknown B/s ETA Unknown (frag 8/80)', ['percent' => 10.0, 'total' => null, 'speed' => null, 'eta' => null, 'fragment' => 8]];
        yield 'size unknown' => ['[download]   12.34MiB at    1.20MiB/s (00:00:10)', ['percent' => null, 'downloaded' => '12.34MiB', 'speed' => '1.20MiB/s']];
        yield 'percentage only' => ['[download]  42.0% at    2.00MiB/s ETA 01:23', ['percent' => 42.0, 'total' => null, 'eta' => '01:23']];
        yield 'finished' => ['[download] 100% of  350.00MiB in 00:04:15 at 1.37MiB/s', ['percent' => 100.0, 'total' => '350.00MiB', 'finished' => true, 'speed' => '1.37MiB/s']];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('lines')]
    public function testItReadsEveryProgressFormat(string $line, array $expected): void
    {
        $progress = YtDlpProgressParser::parseLine($line);

        self::assertNotNull($progress);
        $actual = $progress->toArray();
        foreach ($expected as $key => $value) {
            self::assertSame($value, $actual[$key], $key);
        }
    }

    public function testOtherLinesAreNoProgress(): void
    {
        self::assertNull(YtDlpProgressParser::parseLine('[download] Destination: Show_Ep_03_SUB_ITA.mp4'));
        self::assertNull(YtDlpProgressParser::parseLine('[hlsnative] Downloading m3u8 manifest'));
        self::assertNull(YtDlpProgressParser::parseLine('[download] Show_Ep_03_SUB_ITA.mp4 has already been downloaded'));
    }

    public function testChunksAreJoinedIntoLines(): void
    {
        // The process output comes in pieces, and yt-dlp separates its updates with "\r" on a terminal
        $parser = new YtDlpProgressParser();

        $first = $parser->feed("[download] Destination: x.mp4\n[download]  10.0% of  100.00MiB at  1.00MiB/s ETA 01:30\r[download]  2");
        $second = $parser->feed("0.0% of  100.00MiB at  1.00MiB/s ETA 01:20\r");

        self::assertSame([10.0], array_map(static fn(DownloadProgress $p) => $p->percent, $first));
        self::assertSame([20.0], array_map(static fn(DownloadProgress $p) => $p->percent, $second), 'never "2%" from a cut line');
    }
}
