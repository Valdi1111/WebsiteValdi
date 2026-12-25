<?php

namespace App\AnimeBundle\Service\Provider;

use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\EpisodeFileLink;
use App\AnimeBundle\Model\ProviderEpisode;
use App\AnimeBundle\Model\ProviderEpisodeList;
use App\AnimeBundle\Model\ScrapedEpisode;
use App\AnimeBundle\Model\TrackerIdentifier;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsAlias('anime.provider.' . self::PROVIDER_NAME)]
#[AsAlias(AnimeProviderInterface::class, target: self::PROVIDER_NAME)]
#[AutoconfigureTag(name: 'anime.provider', attributes: ['key' => self::PROVIDER_NAME])]
readonly class AnimeUnityProvider extends AbstractAnimeProvider
{
    public const string PROVIDER_NAME = "animeunity";

    /** The site puts at most this many episodes in a page; it loads the others of a long series while browsing */
    public const int EPISODES_PER_PAGE = 120;

    public function __construct(
        #[Target('anime.animeunity.client')]
        HttpClientInterface $httpClient,
        #[Autowire(param: 'anime.animeunity.url_regex')]
        string $websiteUrlRegex,
        #[Autowire(param: 'anime.animeunity.url')]
        string $websiteUrl,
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
        return [];
    }

    /**
     * Extract download url and file name from the embed page
     *
     * @param string $embedUrl
     * @throws ScrapeParsingException
     */
    private function scrapeEpisodeFile(string $embedUrl): EpisodeFileLink
    {
        $embedCrawler = $this->fetchPage($embedUrl);
        $scripts = $embedCrawler->filter("script");
        $data = [];

        foreach ($scripts as $script) {
            $text = $script->textContent;
            if (!str_contains($text, "window.")) {
                continue;
            }

            // Normalize line breaks to spaces for cross-line token analysis
            $cleanText = trim(preg_replace("/\r\n|\n|\r/", " ", $text));

            // 1. Match direct scalar assignments (e.g. window.downloadUrl = 'https://...'; or without trailing semicolon)
            if (preg_match_all("/window\.(?<key>[a-zA-Z0-9_]+)\s*=\s*['\"](?<value>[^'\"]+)['\"]\s*;?/i", $cleanText, $stringMatches, PREG_SET_ORDER)) {
                foreach ($stringMatches as $match) {
                    $data[$match['key']] = trim($match['value']);
                }
            }

            // 2. Match boolean or numeric scalar assignments (e.g. window.canPlayFHD = true;)
            if (preg_match_all("/window\.(?<key>[a-zA-Z0-9_]+)\s*=\s*(?<value>true|false|\d+)\s*;?/i", $cleanText, $literalMatches, PREG_SET_ORDER)) {
                foreach ($literalMatches as $match) {
                    $val = trim($match['value']);
                    $data[$match['key']] = match ($val) {
                        'true' => true,
                        'false' => false,
                        default => is_numeric($val) ? (int) $val : $val,
                    };
                }
            }

            // 3. Match array assignments (e.g. window.streams = [...];)
            if (preg_match_all("/window\.(?<key>[a-zA-Z0-9_]+)\s*=\s*(?<value>\[.*?\])\s*;?/i", $cleanText, $arrayMatches, PREG_SET_ORDER)) {
                foreach ($arrayMatches as $match) {
                    $key = $match['key'];
                    $rawJson = trim($match['value']);
                    if (json_validate($rawJson)) {
                        $data[$key] = json_decode($rawJson, true);
                    }
                }
            }

            // 4. Match object assignments (e.g. window.video = { ... };)
            if (preg_match_all("/window\.(?<key>[a-zA-Z0-9_]+)\s*=\s*(?<value>\{[^{}]*(?:\{[^{}]*\}[^{}]*)*\})\s*;?/i", $cleanText, $objMatches, PREG_SET_ORDER)) {
                foreach ($objMatches as $match) {
                    $key = $match['key'];
                    $rawJson = trim($match['value']);

                    if (json_validate($rawJson)) {
                        $data[$key] = json_decode($rawJson, true);
                    } else {
                        // Remove trailing commas before closing braces
                        $normalized = preg_replace("/,\s*}/", "}", $rawJson);
                        // Convert single quoted or unquoted keys to double quoted keys
                        $normalized = preg_replace("/([{,]\s*)(['\"])?([a-zA-Z0-9_]+)\2(\s*:)/", '$1"$3"$4', $normalized);
                        // Convert single quoted string values to double quoted string values
                        $normalized = preg_replace("/:\s*'([^']*)'/", ': "$1"', $normalized);

                        if (json_validate($normalized)) {
                            $data[$key] = json_decode($normalized, true);
                        }
                    }
                }
            }
        }

        if (empty($data['downloadUrl'])) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Failed to scrape downloadUrl parameter from $embedUrl");
        }

        $downloadUrl = $data['downloadUrl'];
        $filename = null;

        // Resolution strategy 1: extract 'filename' query parameter from the download URL
        $parsedUrl = parse_url($downloadUrl);
        if (!empty($parsedUrl['query'])) {
            parse_str($parsedUrl['query'], $queryParams);
            if (!empty($queryParams['filename'])) {
                $filename = $queryParams['filename'];
            }
        }

        // Resolution strategy 2: fallback to window.video.name or window.video.filename if present
        if (empty($filename) && !empty($data['video'])) {
            $filename = !empty($data['video']['name']) ? $data['video']['name'] : ($data['video']['filename'] ?? null);
        }

        // Resolution strategy 3: fallback to the last segment of the download URL path
        if (empty($filename) && !empty($parsedUrl['path'])) {
            $filename = basename($parsedUrl['path']);
        }

        if (empty($filename)) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Failed to resolve filename for embed $embedUrl");
        }

        $cleanFilename = str_replace(' ', '_', $filename);

        return new EpisodeFileLink($downloadUrl, $cleanFilename);
    }

    private function scrapeEpisodeDataFromPage(Crawler $crawler): ?array
    {
        $videoPlayer = $crawler->filter("video-player");
        if ($videoPlayer->count() !== 1) {
            return null;
        }

        $data = [];
        foreach ($videoPlayer->first()->getNode(0)->attributes as $attr) {
            $data[$attr->name] = $attr->value;
            if (json_validate($attr->value)) {
                $data[$attr->name] = json_decode($attr->value, true);
            }
        }

        return $data;
    }

    /**
     * The data of an anime page.
     *
     * @throws ScrapeParsingException
     */
    private function fetchPageData(string $pagePath): array
    {
        $pageData = $this->scrapeEpisodeDataFromPage($this->fetchPage($pagePath));
        if (!is_array($pageData['anime'] ?? null) || !is_array($pageData['episodes'] ?? null)) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Failed to parse anime page structure at: $pagePath");
        }

        return $pageData;
    }

    /**
     * The episodes and the tracker ids of the data of an anime page.
     */
    private function episodeListOf(array $pageData): ProviderEpisodeList
    {
        $episodes = [];
        foreach ($pageData['episodes'] as $episode) {
            $episodes[] = new ProviderEpisode(
                (string) $episode['number'],
                // Relative URL of an episode page: "/anime/<anime id>-<slug>/<episode id>"
                "/anime/{$pageData['anime']['id']}-{$pageData['anime']['slug']}/{$episode['id']}",
                $episode['id'] == ($pageData['episode']['id'] ?? null),
            );
        }

        $trackers = [];
        if (!empty($pageData['anime']['mal_id'])) {
            $trackers[] = TrackerIdentifier::fromMyAnimeList((int) $pageData['anime']['mal_id']);
        }
        if (!empty($pageData['anime']['anilist_id'])) {
            $trackers[] = TrackerIdentifier::fromAniList((int) $pageData['anime']['anilist_id']);
        }

        return new ProviderEpisodeList($episodes, $trackers, partial: count($episodes) >= self::EPISODES_PER_PAGE);
    }

    /**
     * @inheritDoc
     *
     * Only the episodes in the page: the ones a long series loads later are not read (see "partial").
     */
    public function listEpisodes(string $pagePath): ProviderEpisodeList
    {
        return $this->episodeListOf($this->fetchPageData($pagePath));
    }

    /**
     * @inheritDoc
     */
    public function scrapeEpisodes(EpisodeDownloadRequest $downloadReq): array
    {
        $pageData = $this->fetchPageData($downloadReq->getUrlPath());
        $page = $this->episodeListOf($pageData);

        // TODO return every episode only when $downloadReq->isAll()
        $episodes = [];
        foreach ($page->episodes as $listed) {
            // Not chosen: skipped before resolving its link
            if (!$downloadReq->wantsEpisode($listed->episodeUrl)) {
                continue;
            }

            $episode = new ScrapedEpisode()
                ->setProvider(self::PROVIDER_NAME)
                ->setEpisodeUrl($listed->episodeUrl)
                ->setEpisodeNumber($listed->number)
                ->setTrackers($page->trackers);

            // A missing link only affects this episode: the others of the page are still returned
            try {
                if (!$listed->current) {
                    $link = $this->resolveEpisodeFile($listed->episodeUrl);
                } elseif (!empty($pageData['embed_url'])) {
                    $link = $this->scrapeEpisodeFile($pageData['embed_url']);
                } else {
                    throw new ScrapeParsingException(self::PROVIDER_NAME, "Cannot retrieve embed_url for {$listed->episodeUrl}");
                }
                $episode->setDownloadUrl($link->getDownloadUrl())->setFilename($link->getFilename());
            } catch (ScrapeParsingException $e) {
                // Network errors are not caught: the whole page is tried again later
                $episode->setLinkError($e->getMessage());
            }

            $episodes[] = $episode;
        }

        return $episodes;
    }

    /**
     * @inheritDoc
     */
    public function resolveEpisodeFile(string $episodeUrl): EpisodeFileLink
    {
        $episodeCrawler = $this->fetchPage($episodeUrl);
        $pageData = $this->scrapeEpisodeDataFromPage($episodeCrawler);

        if (!$pageData || empty($pageData['embed_url'])) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Cannot retrieve embed_url for $episodeUrl");
        }

        return $this->scrapeEpisodeFile($pageData['embed_url']);
    }

    /**
     * @inheritDoc
     */
    public static function getProviderName(): string
    {
        return self::PROVIDER_NAME;
    }
}
