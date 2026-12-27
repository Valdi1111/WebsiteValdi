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
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsAlias('anime.provider.' . self::PROVIDER_NAME)]
#[AsAlias(AnimeProviderInterface::class, target: self::PROVIDER_NAME)]
#[AutoconfigureTag(name: 'anime.provider', attributes: ['key' => self::PROVIDER_NAME])]
readonly class AnimeUnityProvider extends AbstractAnimeProvider
{
    public const string PROVIDER_NAME = "animeunity";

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
     *
     * "Ultimi episodi" of the home, as its "Sub" button loads it.
     */
    public function fetchLatestEpisodeUrls(): array
    {
        $videos = $this->fetchJsonList('/api/home/latest-episodes?per_page=20&page=1&language=sub', 'data');

        return array_reverse(array_map(fn(array $video): string => $this->episodeUrl($video['episode']['anime'], $video), $videos));
    }

    /**
     * @inheritDoc
     */
    public function fetchTrackers(string $pagePath): array
    {
        return $this->trackersOf($this->fetchPageData($pagePath)['anime']);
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

    /**
     * The data of an anime page: "anime", "loadedEpisodes", and the "episode", "video" and "embedUrl" of the URL (null
     * for an anime without episodes).
     *
     * @throws ScrapeParsingException
     */
    private function fetchPageData(string $pagePath): array
    {
        $app = $this->fetchPage($pagePath)->filter('#app');
        $data = json_decode($app->count() === 1 ? (string) $app->attr('data-page') : '', true)['props'] ?? null;
        if (!is_array($data['anime'] ?? null) || !is_array($data['loadedEpisodes']['episodes'] ?? null) || ($data['loadedEpisodes']['tab_size'] ?? 0) < 1) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Failed to parse anime page structure at: $pagePath");
        }

        return $data;
    }

    /**
     * The list $key of a JSON answer of the site.
     *
     * @throws ScrapeParsingException
     */
    private function fetchJsonList(string $path, string $key): array
    {
        $this->fetchPage($path);
        $data = json_decode($this->httpBrowser->getResponse()->getContent(), true);
        if (!is_array($data[$key] ?? null)) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "No \"$key\" in the answer of $path");
        }

        return $data[$key];
    }

    /**
     * Every episode of the anime of a page. The page has only the group of its episode (120 numbers): the other groups
     * of a long series are read one by one, as the site does when they are opened.
     *
     * @throws ScrapeParsingException
     */
    private function fetchEveryEpisode(array $pageData): array
    {
        $loaded = $pageData['loadedEpisodes'];
        $episodes = [];
        for ($start = $loaded['offset']; $start < $loaded['offset'] + $loaded['total']; $start += $loaded['tab_size']) {
            $group = $start === $loaded['start']
                ? $loaded['episodes']
                : $this->fetchJsonList("/api/anime/{$pageData['anime']['id']}/episodes?start=$start", 'episodes');
            $episodes += array_column($group, null, 'id');
        }

        return array_values($episodes);
    }

    /**
     * $episodes as a list, with the tracker ids of the anime. An episode has one video per language, each with its own
     * page: only the ones in the language of the URL are listed ("partial" says that the anime has others).
     */
    private function episodeListOf(array $pageData, array $episodes): ProviderEpisodeList
    {
        $current = $pageData['video'] ?? null;

        $listed = [];
        foreach ($episodes as $episode) {
            $isCurrent = $current !== null && $episode['id'] === $pageData['episode']['id'];
            $video = $isCurrent ? $current : array_find($episode['videos'], static fn(array $video): bool => $video['language'] === ($current['language'] ?? null));
            if ($video !== null) {
                $listed[] = new ProviderEpisode(
                    (string) $episode['number'],
                    $this->episodeUrl($pageData['anime'], $video),
                    $isCurrent,
                    array_values(array_map(
                        fn(array $other): string => $this->episodeUrl($pageData['anime'], $other),
                        array_filter($episode['videos'], static fn(array $other): bool => $other['language'] !== $video['language']),
                    )),
                );
            }
        }

        return new ProviderEpisodeList($listed, $this->trackersOf($pageData['anime']), partial: count($listed) < count($episodes));
    }

    /**
     * @return list<TrackerIdentifier>
     */
    private function trackersOf(array $anime): array
    {
        $trackers = [];
        if (!empty($anime['mal_id'])) {
            $trackers[] = TrackerIdentifier::fromMyAnimeList((int) $anime['mal_id']);
        }
        if (!empty($anime['anilist_id'])) {
            $trackers[] = TrackerIdentifier::fromAniList((int) $anime['anilist_id']);
        }

        return $trackers;
    }

    /**
     * Relative URL of the page of a video: "/anime/<anime id>-<slug>/<video id>". The site only needs the video id: with
     * an old anime id or slug it redirects.
     */
    private function episodeUrl(array $anime, array $video): string
    {
        return "/anime/{$anime['id']}-{$anime['slug']}/{$video['id']}";
    }

    /**
     * @inheritDoc
     */
    public function listEpisodes(string $pagePath): ProviderEpisodeList
    {
        $pageData = $this->fetchPageData($pagePath);

        return $this->episodeListOf($pageData, $this->fetchEveryEpisode($pageData));
    }

    /**
     * @inheritDoc
     */
    public function scrapeEpisodes(EpisodeDownloadRequest $downloadReq): array
    {
        $pageData = $this->fetchPageData($downloadReq->getUrlPath());
        // Only the episode of the URL, unless every episode or a choice of episodes is asked
        $page = $this->episodeListOf($pageData, $downloadReq->looksAtAllEpisodes()
            ? $this->fetchEveryEpisode($pageData)
            : array_filter([$pageData['episode'] ?? null]));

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
                ->setOtherLanguageUrls($listed->otherLanguageUrls)
                ->setTrackers($page->trackers);

            // A missing link only affects this episode: the others of the page are still returned
            try {
                $link = $listed->current
                    ? $this->episodeFileOf($pageData, $listed->episodeUrl)
                    : $this->resolveEpisodeFile($listed->episodeUrl);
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
        return $this->episodeFileOf($this->fetchPageData($episodeUrl), $episodeUrl);
    }

    /**
     * @throws ScrapeParsingException
     */
    private function episodeFileOf(array $pageData, string $episodeUrl): EpisodeFileLink
    {
        if (empty($pageData['embedUrl'])) {
            throw new ScrapeParsingException(self::PROVIDER_NAME, "Cannot retrieve embedUrl for $episodeUrl");
        }

        return $this->scrapeEpisodeFile($pageData['embedUrl']);
    }

    /**
     * @inheritDoc
     */
    public static function getProviderName(): string
    {
        return self::PROVIDER_NAME;
    }
}
