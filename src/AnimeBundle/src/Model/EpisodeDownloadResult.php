<?php

namespace App\AnimeBundle\Model;

use App\AnimeBundle\Entity\EpisodeDownload;

/**
 * Outcome of one episode of a download request (or of a retry / provider switch), with the download it concerns.
 *
 * The results of a download request also say which episode of the page they are about (the scraped episode URL and
 * number: the key of a row of the "Add download" preview, since a new download has no id yet and the download of the
 * result may be another record), the downloads of another provider that this episode retired, and whether the anime
 * has no season folder (the file goes to the temp folder). A retry or a provider switch reads no page: no episode
 * URL nor number; a provider switch still says which downloads of the old provider it retired.
 */
readonly class EpisodeDownloadResult
{
    /**
     * @param list<EpisodeDownload> $retired
     * @param ?bool $noSeasonFolder null when the episode gets no file (refused, already handled) or has no trigger
     *                              tracker (no season folder can apply)
     */
    public function __construct(
        private EpisodeDownloadOutcome $outcome,
        private EpisodeDownload        $download,
        private ?string                $message = null,
        private ?string                $episodeUrl = null,
        private ?string                $providerEpisode = null,
        private array                  $retired = [],
        private ?bool                  $noSeasonFolder = null,
    ) {
    }

    /**
     * The same result, about the scraped episode it came from
     *
     * @param list<EpisodeDownload> $retired
     */
    public function withEpisode(ScrapedEpisode $episode, array $retired, ?bool $noSeasonFolder): self
    {
        return new self($this->outcome, $this->download, $this->message, $episode->getEpisodeUrl(), $episode->getEpisodeNumber(), $retired, $noSeasonFolder);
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

    /**
     * URL of the scraped episode page (relative, as the provider gives it), null for a retry or a provider switch
     */
    public function getEpisodeUrl(): ?string
    {
        return $this->episodeUrl;
    }

    /**
     * Episode number on the scraped page, null for a retry or a provider switch
     */
    public function getProviderEpisode(): ?string
    {
        return $this->providerEpisode;
    }

    /**
     * Downloads of the provider the series left that this episode refused (failed or interrupted ones)
     *
     * @return list<EpisodeDownload>
     */
    public function getRetired(): array
    {
        return $this->retired;
    }

    /**
     * For an episode that gets a file (EpisodeDownloadOutcome::writesFile()): true when the anime of the trigger tracker
     * has no season folder (the file goes to the temp folder), false when it has one. Null for the other outcomes and
     * without a trigger tracker.
     */
    public function hasNoSeasonFolder(): ?bool
    {
        return $this->noSeasonFolder;
    }
}
