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
     * @param callable(): bool|null $isCancelled asked every few seconds: true stops the download and makes this method
     *                                           throw. Not asked any more once the whole file has arrived
     */
    public function download(EpisodeDownload $episode, ?callable $onProgress = null, ?string $outputFile = null, ?callable $isCancelled = null): void;

    public function supports(EpisodeDownload $episode): bool;
}
