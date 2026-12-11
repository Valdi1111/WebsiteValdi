<?php

namespace App\AnimeBundle\Model;

use App\AnimeBundle\Entity\EpisodeDownload;

/**
 * Outcome of one episode of a download request (or of a retry / provider switch), with the download it concerns.
 */
readonly class EpisodeDownloadResult
{
    public function __construct(
        private EpisodeDownloadOutcome $outcome,
        private EpisodeDownload        $download,
        private ?string                $message = null,
    ) {
    }

    public function getOutcome(): EpisodeDownloadOutcome
    {
        return $this->outcome;
    }

    public function getDownload(): EpisodeDownload
    {
        return $this->download;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }
}
