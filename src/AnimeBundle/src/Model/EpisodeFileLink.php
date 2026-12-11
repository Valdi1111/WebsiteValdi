<?php

namespace App\AnimeBundle\Model;

/**
 * Direct download link of an episode and the file name the provider gives it.
 */
readonly class EpisodeFileLink
{
    public function __construct(
        private string $downloadUrl,
        private string $filename,
    ) {
    }

    public function getDownloadUrl(): string
    {
        return $this->downloadUrl;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }
}
