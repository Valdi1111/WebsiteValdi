<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\ProviderFetchException;
use App\AnimeBundle\Exception\ScrapeParsingException;
use App\AnimeBundle\Exception\SiteUnavailableException;
use App\AnimeBundle\Exception\UnsupportedWebsiteException;
use App\AnimeBundle\Model\EpisodeDownloadRequest;
use App\AnimeBundle\Model\ProviderEpisodeList;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;

/**
 * Looks for the missing episodes of a season folder on the provider page of its anime, for "Download missing" (see the
 * bundle README, "Missing episodes"). It only says which episode URLs of which page they are: "Add download" then
 * previews and downloads them like any other choice of episodes.
 *
 * Only the episodes never downloaded, and only the ones of this anime when several share the folder (each has its own
 * page). The others have a download already: "Retry" is their way.
 */
readonly class MissingEpisodesFinder
{
    /** The page was read: "episodes" and "not_found" say which missing episodes it has */
    public const string READY = 'ready';
    /** No episode of this anime is missing without a download (any more) */
    public const string NOTHING_MISSING = 'nothing_missing';
    /** The files cannot be read: an episode added by hand, without download, would look missing */
    public const string LIBRARY_UNREACHABLE = 'library_unreachable';
    /** The anime has no accepted download to take the page from */
    public const string NO_PAGE = 'no_page';
    /** The page cannot be reached or read, or lists no episode */
    public const string UNREADABLE = 'unreadable';
    /** The page is the one of another anime */
    public const string OTHER_ANIME = 'other_anime';

    public function __construct(
        private SeasonFolderRepository    $seasonFolders,
        private SeasonFolderDetails       $details,
        private EpisodeDownloadRepository $downloads,
        private AnimeProviderLocator      $providers,
        private EpisodeNumberCalculator   $calculator,
    ) {
    }

    /**
     * @param ?string $url an episode page of the anime (already validated as a URL); null: the page of the latest accepted
     *                     download of the anime, built here from its record
     * @return array{status: string, message: ?string, provider: ?string, page_url: ?string, missing: string, episodes: list<array{episode_url: string, provider_episode: string, episodes: string}>, found: string, not_found: string, listed: int, partial: bool}|null
     *         null when the anime has no season folder
     * @throws UnsupportedWebsiteException when $url is not of a provider
     */
    public function find(string $tracker, int $id, ?string $url = null): ?array
    {
        $season = $this->seasonFolders->findOneBy(['tracker' => $tracker, 'id' => $id]);
        if ($season === null) {
            return null;
        }
        $report = $this->details->gaps($season);
        // A skipped folder is never read: nothing is missing there
        if ($report->skipped === null && !$report->diskRead) {
            return $this->answer(self::LIBRARY_UNREACHABLE, [], message: 'The files of the folder are unknown, so an episode added by hand would look missing. Try again when the library is back.');
        }
        $holes = $report->holes($id, MissingReason::never_downloaded);
        if ($holes === []) {
            return $this->answer(self::NOTHING_MISSING, [], message: 'No episode of this anime is missing without a download.');
        }

        if ($url === null) {
            $latest = $this->downloads->findLatestAccepted($tracker, $id);
            if ($latest !== null && $this->providers->has((string) $latest->getProvider())) {
                $url = $this->providers->get($latest->getProvider())->getWebsiteUrl() . $latest->getEpisodeUrl();
            }
        }
        if ($url === null) {
            return $this->answer(self::NO_PAGE, $holes, message: 'This anime has no download to take its provider page from.');
        }
        $request = new EpisodeDownloadRequest()->setUrl($url);
        $provider = $this->providers->getService($request);

        try {
            $list = $provider->listEpisodes($request->getUrlPath());
        } catch (SiteUnavailableException|ProviderFetchException|ScrapeParsingException $e) {
            return $this->answer(self::UNREADABLE, $holes, $provider::getProviderName(), $url, $e->getMessage());
        }
        if ($list->episodes === []) {
            return $this->answer(self::UNREADABLE, $holes, $provider::getProviderName(), $url, 'The page lists no episode.');
        }
        $pageAnime = $list->trackerId($tracker);
        if ($pageAnime !== null && $pageAnime !== $id) {
            return $this->answer(self::OTHER_ANIME, $holes, $provider::getProviderName(), $url, sprintf('The page is the one of anime %d, not of anime %d.', $pageAnime, $id));
        }

        return $this->answer(self::READY, $holes, $provider::getProviderName(), $url, list: $list, episodes: $this->match($season, $list, $holes));
    }

    /**
     * The episodes of the page that are holes of the folder: provider number + offset, as a download would be numbered.
     *
     * @param list<int> $holes
     * @return list<array{0: string, 1: string, 2: non-empty-list<int>}> episode URL, provider number and the holes it fills
     */
    private function match(SeasonFolder $season, ProviderEpisodeList $list, array $holes): array
    {
        $matches = [];
        foreach ($list->episodes as $episode) {
            try {
                $numbers = $this->calculator->compute($episode->number, null, (int) $season->getEpisodeOffset())->getNumbers();
            } catch (InvalidEpisodeNumberException) {
                // Below zero after the offset: an episode this folder can never have
                continue;
            }
            $filled = array_values(array_filter($holes, static fn(int $hole): bool => in_array($hole, $numbers, true)));
            if ($filled !== []) {
                $matches[$episode->episodeUrl] = [$episode->episodeUrl, $episode->number, $filled];
            }
        }

        return array_values($matches);
    }

    /**
     * @param list<int> $holes
     * @param list<array{0: string, 1: string, 2: non-empty-list<int>}> $episodes see match()
     */
    private function answer(string $status, array $holes, ?string $provider = null, ?string $url = null, ?string $message = null, ?ProviderEpisodeList $list = null, array $episodes = []): array
    {
        $found = array_values(array_filter($holes, static fn(int $hole): bool => array_any($episodes, static fn(array $match): bool => in_array($hole, $match[2], true))));

        return [
            'status' => $status,
            'message' => $message,
            'provider' => $provider,
            'page_url' => $url,
            'missing' => SeasonGapsReport::ranges($holes),
            'episodes' => array_map(static fn(array $match): array => [
                'episode_url' => $match[0],
                'provider_episode' => $match[1],
                'episodes' => SeasonGapsReport::ranges($match[2]),
            ], $episodes),
            'found' => SeasonGapsReport::ranges($found),
            'not_found' => $list === null ? '' : SeasonGapsReport::ranges(array_values(array_diff($holes, $found))),
            'listed' => count($list->episodes ?? []),
            'partial' => $list->partial ?? false,
        ];
    }
}
