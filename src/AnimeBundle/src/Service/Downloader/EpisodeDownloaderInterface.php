<?php

namespace App\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\DownloadProgress;

interface EpisodeDownloaderInterface
{
    /**
     * Download the episode into its folder, as its file name or as $outputFile (a temporary name, when an existing
     * file is being replaced).
     *
     * @param callable(DownloadProgress): void|null $onProgress called for every progress line of the download
     */
    public function download(EpisodeDownload $episode, ?callable $onProgress = null, ?string $outputFile = null): void;

    public function supports(EpisodeDownload $episode): bool;
}
