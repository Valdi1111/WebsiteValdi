<?php

namespace App\Tests\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Exception\DownloadCancelledException;
use App\AnimeBundle\Service\Downloader\YoutubeDlDownloader;
use App\AnimeBundle\Service\Library\LibraryRoots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * When a cancellation stops yt-dlp (a shell script here).
 */
class YoutubeDlDownloaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/yt-dlp-test-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->dir . '/library');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testACancelledDownloadThrows(): void
    {
        $this->expectException(DownloadCancelledException::class);

        $this->download('echo "[download]  10.0% of 350.00MiB at 2.00MiB/s ETA 02:30"; exec sleep 30', static fn(): bool => true);
    }

    public function testItIsNotStoppedOnceTheWholeFileHasArrived(): void
    {
        $finished = false;

        // The post-processing lasts longer than the time between two checks
        $this->download('echo "[download] 100% of 350.00MiB in 00:02:55 at 2.00MiB/s"; sleep 2.2; touch "$(dirname "$0")/processed"', static function () use (&$finished): bool {
            return $finished;
        }, static function () use (&$finished): void {
            $finished = true;
        });

        self::assertFileExists($this->dir . '/processed');
    }

    private function download(string $script, callable $isCancelled, ?callable $onProgress = null): void
    {
        file_put_contents($this->dir . '/yt-dlp', "#!/bin/sh\n$script\n");
        chmod($this->dir . '/yt-dlp', 0755);
        $download = new EpisodeDownload()->setFolder('/Show')->setFile('Show_Ep_03.mp4')->setDownloadUrl('https://cdn.example/3.mp4');

        new YoutubeDlDownloader($this->dir . '/yt-dlp', new LibraryRoots($this->dir . '/library'))
            ->download($download, $onProgress, isCancelled: $isCancelled);
    }
}
