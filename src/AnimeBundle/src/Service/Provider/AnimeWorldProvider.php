<?php

namespace App\AnimeBundle\Service\Provider;

use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeFileLink;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsAlias('anime.provider.' . self::PROVIDER_NAME)]
#[AsAlias(AnimeProviderInterface::class, target: self::PROVIDER_NAME)]
#[AutoconfigureTag(name: 'anime.provider', attributes: ['key' => self::PROVIDER_NAME])]
readonly class AnimeWorldProvider extends AbstractAnimeProvider
{
    public const string PROVIDER_NAME = "animeworld";

    public const string URL_REGEX = "/^\/play\/(?<animeLink>.+?)\.(?<animeIdentifier>[^\/]+)\/(?<episodeToken>[^\/]+)$/";

    public function __construct(
        #[Target('anime.animeworld.client')]
        HttpClientInterface         $httpClient,
        #[Target('node_services.client')]
        private HttpClientInterface $nodeServicesClient,
        #[Autowire(param: 'anime.animeworld.url_regex')]
        string                      $websiteUrlRegex,
        #[Autowire(param: 'anime.animeworld.url')]
        string                      $websiteUrl,
    )
    {
        parent::__construct($httpClient, $websiteUrl, $websiteUrlRegex);
    }

    /**
     * @inheritDoc
     */
    public function supports(string $url): bool
    {
        return preg_match($this->getWebsiteUrlRegex(), $url);
    }

    /**
     * @inheritDoc
     */
    public function fetchLatestEpisodeUrls(): array
    {
        $crawler = $this->fetchPage();

        $urlPaths = $crawler
            ->filter("#main .widget-body .content[data-name='sub'] .film-list > .item > .inner > a.name")
            ->each(fn(Crawler $node) => $node->attr("href"));

        return array_reverse($urlPaths);
    }

    /**
     * @inheritDoc
     *
     * An empty answer of the node service means the page has no link yet (ScrapeParsingException); a failing node
     * service is a network error (SiteUnavailableException), which callers retry sooner.
     */
    public function resolveEpisodeFile(string $episodeUrl): EpisodeFileLink
    {
        if (!preg_match(self::URL_REGEX, $episodeUrl, $matches)) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Episode URL does not match expected pattern: {$episodeUrl}");
        }

        $episodeToken = $matches['episodeToken'];

        try {
            $response = $this->nodeServicesClient->request(Request::METHOD_GET, "/animeworld/extract-url", [
                'query' => [
                    'url' => "{$this->getWebsiteUrl()}/api/episode/serverPlayerAnimeWorld?id=$episodeToken"
                ]
            ]);
            $data = $response->toArray();
        } catch (\Throwable $e) {
            // The node service or the site could not answer: a network error, not an episode without link
            throw new SiteUnavailableException(sprintf("[%s] The node service could not resolve the download link: %s", self::PROVIDER_NAME, $e->getMessage()), 0, $e);
        }

        if (empty($data['url'])) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Node extraction service returned an empty URL for token: {$episodeToken}");
        }

        $dlUrl = $data['url'];
        $cleanDownloadUrl = str_replace("download-file.php?id=", "", $dlUrl);
        $filename = self::filenameFromUrl($cleanDownloadUrl);
        if ($filename === '') {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "No file name in the download URL: {$dlUrl}");
        }

        return new EpisodeFileLink($cleanDownloadUrl, $filename);
    }

    /**
     * The file name of a download URL: its last segment, without query string nor fragment. Taking everything after
     * the last "/" once left a trailing "?" in some file names (and in their records).
     */
    public static function filenameFromUrl(string $url): string
    {
        $path = (string) preg_replace('/[?#].*$/s', '', $url);
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /**
     * Get id from anime page and button id
     *
     * @param Crawler $crawler anime page
     * @param string $buttonId button id
     * @return int|null id
     */
    private function scrapeIdFromButton(Crawler $crawler, string $buttonId): ?int
    {
        $btn = $crawler->filter("#" . $buttonId);
        if ($btn->count() !== 1) {
            return null;
        }
        $link = $btn->first()->attr("href");
        $id = substr($link, strrpos($link, '/') + 1);

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @inheritDoc
     */
    public function scrapeEpisodes(EpisodeDownloadRequest $downloadReq): array
    {
        // TODO add option to download missed episodes
        $globalCrawler = $this->fetchPage($downloadReq->getUrlPath());
        $malId = $this->scrapeIdFromButton($globalCrawler, 'mal-button');
        $alId = $this->scrapeIdFromButton($globalCrawler, 'anilist-button');

        $episodes = [];
        // Only the episode of the URL, unless every episode or a choice of episodes is asked
        $items = $globalCrawler->filter("div.server.active ul.episodes.range li.episode a" . ($downloadReq->looksAtAllEpisodes() ? "" : ".active"));

        foreach ($items as $item) {
            $itemCrawler = new Crawler($item);
            $episodeUrl = $itemCrawler->attr("href");
            // Not chosen: skipped before resolving its link (one request to the node service per episode)
            if (!$downloadReq->wantsEpisode((string) $episodeUrl)) {
                continue;
            }

            $episode = new ScrapedEpisode()
                ->setProvider(self::PROVIDER_NAME)
                ->setEpisodeUrl($episodeUrl)
                ->setEpisodeNumber($itemCrawler->attr("data-episode-num"));

            // A missing link (episode announced before its file is online) only affects this episode
            try {
                $link = $this->resolveEpisodeFile($episodeUrl);
                $episode->setDownloadUrl($link->getDownloadUrl())->setFilename($link->getFilename());
            } catch (ScrapeParsingException $e) {
                $episode->setLinkError($e->getMessage());
            }

            if ($malId !== null) {
                $episode->addTracker(TrackerIdentifier::fromMyAnimeList($malId));
            }
            if ($alId !== null) {
                $episode->addTracker(TrackerIdentifier::fromAniList($alId));
            }

            $episodes[] = $episode;
        }

        return $episodes;
    }

    /**
     * @inheritDoc
     */
    public static function getProviderName(): string
    {
        return self::PROVIDER_NAME;
    }
}
