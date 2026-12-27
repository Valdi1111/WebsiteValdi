<?php

namespace App\AnimeBundle\Service\Provider;

use App\AnimeBundle\Exception\ProviderFetchException;
use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeFileLink;
use App\AnimeBundle\Model\ProviderEpisodeList;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;

interface AnimeProviderInterface
{
    /**
     * Determine if the provider can handle the given URL
     *
     * @param string $url
     * @return bool
     */
    public function supports(string $url): bool;

    /**
     * The page URLs (relative) of the subtitled episodes published last, as the home of the site lists them, oldest first
     *
     * @return string[]
     * @throws SiteUnavailableException
     * @throws ProviderFetchException
     * @throws ScrapeParsingException when the list cannot be parsed
     */
    public function fetchLatestEpisodeUrls(): array;

    /**
     * The tracker ids of the anime of an episode page: one page read, no download link resolved.
     *
     * @param string $pagePath path of an episode page of the anime, as stored in EpisodeDownload::getEpisodeUrl()
     * @return list<TrackerIdentifier>
     * @throws SiteUnavailableException when the anime page cannot be reached
     * @throws ProviderFetchException when the anime page answers with an error
     * @throws ScrapeParsingException when the anime page cannot be parsed
     */
    public function fetchTrackers(string $pagePath): array;

    /**
     * The episodes of an anime page, with their number and URL, no download link resolved: one page read, or a few for a
     * long series. A page without episodes gives an empty list.
     *
     * @param string $pagePath path of an episode page of the anime, as stored in EpisodeDownload::getEpisodeUrl()
     * @throws SiteUnavailableException when the anime page cannot be reached
     * @throws ProviderFetchException when the anime page answers with an error
     * @throws ScrapeParsingException when the anime page cannot be parsed
     */
    public function listEpisodes(string $pagePath): ProviderEpisodeList;

    /**
     * Scrape episode metadata and download references.
     *
     * An episode whose download link cannot be resolved is still returned, without download URL and file name and
     * with the reason in getLinkError(): one episode without a link must not hide the others.
     *
     * @param EpisodeDownloadRequest $downloadReq download request data
     * @return ScrapedEpisode[]
     * @throws SiteUnavailableException when the anime page cannot be reached
     * @throws ProviderFetchException when the anime page answers with an error
     * @throws ScrapeParsingException when the anime page cannot be parsed
     */
    public function scrapeEpisodes(EpisodeDownloadRequest $downloadReq): array;

    /**
     * Resolve a fresh direct download link and the provider file name of an episode page.
     *
     * @param string $episodeUrl episode page path, as stored in EpisodeDownload::getEpisodeUrl()
     * @throws SiteUnavailableException
     * @throws ProviderFetchException
     * @throws ScrapeParsingException when the page has no download link (yet)
     */
    public function resolveEpisodeFile(string $episodeUrl): EpisodeFileLink;

    /**
     * Website base url
     *
     * @return string
     */
    public function getWebsiteUrl(): string;

    /**
     * Website regex url
     *
     * @return string
     */
    public function getWebsiteUrlRegex(): string;

    /**
     * Unique identifier for the provider (e.g. 'animeworld', 'animeunity')
     */
    public static function getProviderName(): string;
}
