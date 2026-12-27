<?php

namespace App\AnimeBundle\Model;

use Symfony\Component\Validator\Constraints as Assert;

class EpisodeDownloadRequest
{

    #[Assert\NotBlank(message: 'The URL of an episode page is required.')]
    #[Assert\Url]
    private string $url = '';

    private bool $all = false;

    private bool $filter = true;

    private bool $manual = false;

    private bool $save = true;

    private int $delay = 0;

    /**
     * Only these episodes of the page (their episode URLs, relative paths as the providers give them, e.g. the
     * "episode_url" of the rows of a preview); null for every episode the request selects. An empty list is refused:
     * it would select nothing, or everything if it were taken for null.
     *
     * @var list<string>|null
     */
    #[Assert\Count(min: 1, max: self::MAX_EPISODE_URLS, minMessage: 'Choose at least one episode.', maxMessage: 'At most {{ limit }} episodes per request.')]
    #[Assert\All([new Assert\Type('string'), new Assert\NotBlank(), new Assert\Length(max: 255)])]
    private ?array $episodeUrls = null;

    public const int MAX_EPISODE_URLS = 500;

    /**
     * Episode url without hostname
     * @return string
     */
    public function getUrl(): string
    {
        return $this->url;
    }

    public function setUrl(string $url): static
    {
        $this->url = $url;
        return $this;
    }

    public function getBaseUrl(): string
    {
        $urlSplits = parse_url($this->getUrl());
        return "{$urlSplits['scheme']}://{$urlSplits['host']}";
    }

    public function getUrlPath(): string
    {
        $urlSplits = parse_url($this->getUrl());
        return $urlSplits['path'];
    }

    /**
     * Query all episodes
     * @return bool
     */
    public function isAll(): bool
    {
        return $this->all;
    }

    public function setAll(bool $all): static
    {
        $this->all = $all;
        return $this;
    }

    /**
     * Ignore if not present in anime cache
     * @return bool
     */
    public function isFilter(): bool
    {
        return $this->filter;
    }

    public function setFilter(bool $filter): static
    {
        $this->filter = $filter;
        return $this;
    }

    /**
     * Whether a user asked for this download (the "Add download" drawer sends it, the console command sets it). Without
     * it the download is automatic: the external program that listens to the AnimeWorld socket sends no such field. With
     * the filter, an automatic download must also pass AutomaticDownloadFilter. It never queues again an episode that an
     * admin cancelled or deleted.
     */
    public function isManual(): bool
    {
        return $this->manual;
    }

    public function setManual(bool $manual): static
    {
        $this->manual = $manual;
        return $this;
    }

    /**
     * Save to database
     * @return bool
     */
    public function isSave(): bool
    {
        return $this->save;
    }

    public function setSave(bool $save): static
    {
        $this->save = $save;
        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getEpisodeUrls(): ?array
    {
        return $this->episodeUrls;
    }

    /**
     * @param list<string>|null $episodeUrls
     */
    public function setEpisodeUrls(?array $episodeUrls): static
    {
        $this->episodeUrls = $episodeUrls === null ? null : array_values($episodeUrls);
        return $this;
    }

    /**
     * Whether the provider must look at every episode of the page: "all", or a choice of episodes (which may be
     * anywhere on the page)
     */
    public function looksAtAllEpisodes(): bool
    {
        return $this->all || $this->episodeUrls !== null;
    }

    /**
     * Whether the episode at $episodeUrl is wanted: always without a choice of episodes, else only when chosen (exact
     * comparison). The providers skip the others before resolving their download link.
     */
    public function wantsEpisode(string $episodeUrl): bool
    {
        return $this->episodeUrls === null || in_array($episodeUrl, $this->episodeUrls, true);
    }

    public function getDelay(): int
    {
        return $this->delay;
    }

    public function setDelay(int $delay): EpisodeDownloadRequest
    {
        $this->delay = $delay;
        return $this;
    }

}