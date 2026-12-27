<?php

namespace App\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Service\Library\LibraryRoots;
use Symfony\Component\Filesystem\Path;
use Exception;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;
use YoutubeDl\Options;
use YoutubeDl\Process\ProcessBuilderInterface;
use YoutubeDl\YoutubeDl;

/**
 * Downloads an episode with yt-dlp (through norkunas/youtube-dl-php). The progress is read from the raw output by
 * YtDlpProgressParser: the wrapper's own progress callback misses the lines of fragmented downloads.
 */
readonly class YoutubeDlDownloader implements EpisodeDownloaderInterface
{
    public function __construct(
        #[Autowire(param: 'anime.youtube_dl.bin_path')]
        private string $youtubeDlBinPath,
        private LibraryRoots $roots,
    ) {
    }

    public function supports(EpisodeDownload $episode): bool
    {
        return true;
    }

    public function download(EpisodeDownload $episode, ?callable $onProgress = null, ?string $outputFile = null, ?callable $isCancelled = null): void
    {
        // The whole file has arrived: only the post-processing is left, which would leave a file half done
        $finished = false;
        $yt = new YoutubeDl($isCancelled === null ? null : self::cancellable(static function () use (&$finished, $isCancelled): bool {
            return !$finished && $isCancelled();
        }));
        if ($this->youtubeDlBinPath) {
            $yt->setBinPath($this->youtubeDlBinPath);
        }

        if ($onProgress !== null) {
            $parser = new YtDlpProgressParser();
            $yt->debug(static function (string $type, string $buffer) use ($parser, $onProgress, &$finished): void {
                // Anything thrown here would fail the download: the progress is only shown
                try {
                    foreach ($parser->feed($buffer) as $progress) {
                        $finished = $progress->finished;
                        $onProgress($progress);
                    }
                } catch (\Throwable) {
                }
            });
        }

        $collection = $yt->download(
            Options::create()
                ->output($outputFile ?? $episode->getFile())
                ->noCheckCertificate(true)
                // yt-dlp creates the missing folders: never under a films library folder that is missing
                ->downloadPath(Path::join($this->roots->existingRoot($episode->getLibrary()), (string) $episode->getFolder()))
                ->url($episode->getDownloadUrl())
                ->fragmentRetries(999)
                ->skipUnavailableFragments(true)
                ->verbose(true)
        );

        foreach ($collection->getVideos() as $video) {
            if ($video->getError() !== null) {
                throw new Exception("YoutubeDl error: " . $video->getError());
            }
        }
    }

    /**
     * Runs yt-dlp in a process that stops when $isCancelled says so.
     *
     * @param \Closure(): bool $isCancelled
     */
    private static function cancellable(\Closure $isCancelled): ProcessBuilderInterface
    {
        return new readonly class($isCancelled) implements ProcessBuilderInterface {
            public function __construct(private \Closure $isCancelled)
            {
            }

            public function build(?string $binPath, ?string $pythonPath, array $arguments = []): Process
            {
                return new CancellableProcess([$binPath ?? 'yt-dlp', ...$arguments], $this->isCancelled);
            }
        };
    }
}
