<?php

namespace App\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Entity\EpisodeDownload;

interface EpisodeDownloaderInterface
{
    /**
     * Download the episode into its folder, as its file name or as $outputFile (a temporary name, when an existing
     * file is being replaced).
     *
     * @param callable(?string $target, string $percentage, string $size, ?string $speed, ?string $eta, ?string $totalTime): void|null $onProgress
     */
    public function download(EpisodeDownload $episode, ?callable $onProgress = null, ?string $outputFile = null): void;

    public function supports(EpisodeDownload $episode): bool;
}
