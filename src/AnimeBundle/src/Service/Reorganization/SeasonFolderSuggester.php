<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\ListAnimeType;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Model\Tracker\TrackerAnimeNode;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\SeasonOneResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * Folder and offset suggestions of the season folder dialog (see the bundle README, "Season folder suggestions").
 * They only fill the form: nothing is applied without the preview and "Apply".
 *
 * 1. Series folders, in this order:
 *    - "current": the series folder of the anime's own season folder (edit);
 *    - "related": the series folders of the season folders of the earlier parts of the series, the anime reached on
 *      the tracker through prequel and parent relations (SeasonOneResolver::chain()). A sequel associated first is
 *      not reached;
 *    - "file_name": from the provider file name of the anime's first download, "Name3_Ep_01_SUB_ITA.mp4" -> "Name3".
 *      A folder of the library root named like the whole name wins ("/MobPsycho100"); else one named like the name
 *      without its trailing digits, when they are a season number (1 or 2 digits, not 0, the shortest first:
 *      "MobPsycho1003" -> "/MobPsycho100", season 3; "SteinsGate0" and "Show2024" are no seasons); else a new folder
 *      named like the whole name. Folder names are compared exactly first, then ignoring case.
 * 2. For every series folder that exists, one suggestion per "Stagione N" folder in it (all of them):
 *    - "continue" when other numbers are already used there (FolderEpisodeNumbers: other anime's records, the
 *      removed ones included, and files without record; never the anime's own). With Y the highest of them, the
 *      offset is 0 when the first known provider episode of the anime is higher than Y (the provider continues the
 *      numbering), otherwise floor(Y) (a range counts with its end, "12.5" gives 12);
 *    - "existing" when nothing else is there: offset 0.
 *    Then a "new_season" folder, unless it exists (it has its own suggestion then): "Stagione 0" for an OVA, special
 *    or movie (file marker or tracker type); else the season the file name gives (seasonInName()); else the season
 *    after the highest one.
 * 3. A series folder from the file name that does not exist gives a "new_series" folder: "/Name/Stagione 1" (or 0).
 *
 * A suggestion "needs confirmation" (the offset is a guess, "confirm" says why):
 * - "continue": the anime has no download yet ("no_downloads"), none of its provider episodes is a number
 *   ("no_episode_number"), or its first known provider episode is neither 1 nor the episode right after Y
 *   ("first_episode");
 * - the others (offset 0): the first known provider episode is not 1 ("first_episode").
 *
 * Tracker calls are network calls (cached for a day): never call this holding the library guard. A tracker error
 * ("tracker_error") may leave some or all related series folders out (the walk goes on past an anime it cannot
 * read), and the file name still gives its suggestions.
 *
 * The films library (when ANIME_FILM_FOLDER is set): "library" is the one the drawer starts on (the library of the
 * anime's season folder; else "films" for a movie on the tracker or in the cached list; else "series"), and "film" is
 * the "Title (Year)" folder of the anime in the films library: the title of the cached list (the tracker's when the
 * anime is not in it) without the characters a file name cannot hold, and the year the tracker gives (none: the title
 * alone, to be completed by hand), with "parts": whether it starts as a film in parts (the season folder's choice, else
 * more than one download not marked as removed). See filmFolderName().
 */
readonly class SeasonFolderSuggester
{
    public const string SOURCE_CURRENT = 'current';
    public const string SOURCE_RELATED = 'related';
    public const string SOURCE_FILE_NAME = 'file_name';

    /** An existing season folder with other episodes: the anime continues after them */
    public const string KIND_CONTINUE = 'continue';
    /** An existing season folder with nothing else in it */
    public const string KIND_EXISTING = 'existing';
    /** A new season folder in an existing series folder */
    public const string KIND_NEW_SEASON = 'new_season';
    /** A new series folder with its season folder */
    public const string KIND_NEW_SERIES = 'new_series';

    /** Why the offset needs a check: the anime has no download yet */
    public const string CONFIRM_NO_DOWNLOADS = 'no_downloads';
    /** Why the offset needs a check: the first known provider episode is not where the numbering would start */
    public const string CONFIRM_FIRST_EPISODE = 'first_episode';
    /** Why the offset needs a check: the anime has downloads, but none of their provider episodes is a number */
    public const string CONFIRM_NO_EPISODE_NUMBER = 'no_episode_number';

    /** Season folders of a series folder: "Stagione 3", "Stagione 03" */
    private const string SEASON_REGEX = '/^Stagione\s*0*(\d+)$/i';

    /** File markers of the episodes that go in "Stagione 0" (lower case) */
    private const array SPECIAL_MARKERS = ['ova', 'special', 'movie'];

    private const array SPECIAL_TYPES = [ListAnimeType::ova, ListAnimeType::special, ListAnimeType::movie, ListAnimeType::tv_special];

    public function __construct(
        private EpisodeDownloadRepository $downloadRepository,
        private SeasonFolderRepository    $seasonFolderRepository,
        private ListAnimeRepository       $listAnimeRepository,
        private SeasonOneResolver         $seasonOne,
        private FolderEpisodeNumbers      $folderNumbers,
        private EpisodeNumberCalculator   $calculator,
        private LibraryScanner            $scanner,
        private LibraryRoots              $roots,
        #[Autowire(param: 'anime.temp_folder')]
        private string                    $tempFolder,
    ) {
    }

    /**
     * @return array{
     *     first_episode: ?string,
     *     provider_name: ?string,
     *     series_folders: list<array{folder: string, source: string, exists: bool, anime: ?array{id: int, title: ?string}}>,
     *     suggestions: list<array{kind: string, folder: string, season: int, offset: int, after_episode: ?string, confirm: ?string, series_source: string}>,
     *     tracker_error: ?string,
     *     unreachable: ?string,
     *     films_enabled: bool,
     *     library: string,
     *     film: ?array{folder: string, title: string, year: ?string, exists: bool, parts: bool},
     * }
     */
    public function suggest(string $tracker, int $id): array
    {
        $downloads = $this->downloadRepository->findSeriesDownloads($tracker, $id);
        $accepted = array_values(array_filter($downloads, static fn(EpisodeDownload $d): bool => !$d->getState()?->isRejected()));
        $firstEpisode = $this->firstEpisode($accepted);
        [$name, $marker] = $this->providerName($accepted);

        $payload = [
            'first_episode' => $firstEpisode === null ? null : $this->calculator->formatEpisodeString([$firstEpisode]),
            'provider_name' => $name,
            'series_folders' => [],
            'suggestions' => [],
            'tracker_error' => null,
            'unreachable' => $this->scanner->unreachableReason(Library::series),
            'films_enabled' => $this->roots->isEnabled(Library::films),
            'library' => Library::series->value,
            'film' => null,
        ];
        $own = $this->seasonFolderRepository->findFresh($tracker, $id);
        // An unmounted disk: no folder can be read, and no folder must look new
        if ($payload['unreachable'] !== null) {
            $payload['library'] = $own?->getLibrary()->value ?? Library::series->value;

            return $payload;
        }

        $listAnime = $this->listAnimeRepository->findOneBy(['id' => $id, 'tracker' => $tracker]);
        $type = $listAnime?->getMediaType();
        $special = ($marker !== null && in_array($marker, self::SPECIAL_MARKERS, true)) || in_array($type, self::SPECIAL_TYPES, true);

        [$candidates, $payload['tracker_error'], $node] = $this->seriesFolders($tracker, $id, $name, $own);

        if ($payload['films_enabled']) {
            $movie = $type === ListAnimeType::movie || $node?->getFormat() === ListAnimeType::movie->value;
            $payload['library'] = $own?->getLibrary()->value ?? ($movie ? Library::films->value : Library::series->value);
            $payload['film'] = $this->film($listAnime?->getTitle() ?: $node?->getTitle(), $node?->getStartDate());
            if ($payload['film'] !== null) {
                // A film in parts: the one of its season folder, else when more than one of its downloads counts
                $counted = array_filter($accepted, static fn(EpisodeDownload $d): bool => $d->getRemovedAt() === null);
                $payload['film']['parts'] = $own?->getLibrary() === Library::films ? $own->isParts() : count($counted) > 1;
            }
        } elseif ($own !== null) {
            $payload['library'] = $own->getLibrary()->value;
        }
        // A folder of its own starts the numbering at 1: a first provider episode after 1 needs a look
        $startConfirm = $firstEpisode !== null && $firstEpisode != 1 ? self::CONFIRM_FIRST_EPISODE : null;

        $suggestions = [];
        foreach ($candidates as $folder => $candidate) {
            $seasonNames = $this->scanner->listSubfolders(Library::series, $folder);
            $exists = $seasonNames !== null;
            $payload['series_folders'][] = ['folder' => $folder, 'source' => $candidate['source'], 'exists' => $exists, 'anime' => $candidate['anime']];

            if (!$exists) {
                // Only a file name gives a series folder that does not exist yet
                if ($candidate['source'] === self::SOURCE_FILE_NAME) {
                    $season = $special ? 0 : 1;
                    $suggestions[] = $this->suggestion(self::KIND_NEW_SERIES, Path::join($folder, 'Stagione ' . $season), $season, 0, null, $startConfirm, $candidate['source']);
                }
                continue;
            }

            // Existing season folders, the highest numbers first
            $seasons = [];
            foreach ($seasonNames as $seasonName) {
                if (preg_match(self::SEASON_REGEX, $seasonName, $matches)) {
                    $seasons[$seasonName] = (int) $matches[1];
                }
            }
            uksort($seasons, static fn(string $a, string $b): int => [$seasons[$b], $a] <=> [$seasons[$a], $b]);

            foreach ($seasons as $seasonName => $season) {
                $seasonFolder = Path::join($folder, (string) $seasonName);
                $highest = FolderEpisodeNumbers::highest($this->folderNumbers->taken(Library::series, $seasonFolder, $downloads));
                if ($highest === null) {
                    $suggestions[] = $this->suggestion(self::KIND_EXISTING, $seasonFolder, $season, 0, null, $startConfirm, $candidate['source']);
                    continue;
                }
                [$offset, $confirm] = $this->continueOffset($highest, $firstEpisode, $accepted !== []);
                $suggestions[] = $this->suggestion(self::KIND_CONTINUE, $seasonFolder, $season, $offset, $this->calculator->formatEpisodeString([$highest]), $confirm, $candidate['source']);
            }

            $newSeason = $special ? 0 : ($this->seasonInName($name, $folder, $candidate['source'] !== self::SOURCE_FILE_NAME) ?? max([0, ...array_values($seasons)]) + 1);
            if (!in_array($newSeason, $seasons, true)) {
                $suggestions[] = $this->suggestion(self::KIND_NEW_SEASON, Path::join($folder, 'Stagione ' . $newSeason), $newSeason, 0, null, $startConfirm, $candidate['source']);
            }
        }

        // One button per folder: the first one (from the most trusted series folder) wins
        $unique = [];
        foreach ($suggestions as $suggestion) {
            $unique[$suggestion['folder']] ??= $suggestion;
        }
        $payload['suggestions'] = array_values($unique);

        return $payload;
    }

    /**
     * The "Title (Year)" folder of a film in the films library, or null without a title.
     *
     * @return array{folder: string, title: string, year: ?string, exists: bool}|null
     */
    private function film(?string $title, ?string $startDate): ?array
    {
        $year = $startDate !== null && preg_match('/^(\d{4})/', $startDate, $matches) ? $matches[1] : null;
        $name = self::filmFolderName((string) $title, $year);
        if ($name === null) {
            return null;
        }

        return [
            'folder' => '/' . $name,
            'title' => (string) $title,
            'year' => $year,
            'exists' => in_array($name, $this->scanner->listSubfolders(Library::films, '/') ?? [], true),
        ];
    }

    /**
     * The name of a film folder, as Plex recognizes it: "Title (Year)", or the title alone without a year.
     *
     * The title loses the characters a file name cannot hold or that some systems refuse (":", "\", "?", "*", '"',
     * "<", ">", "|"; a "/" becomes a space), a leading dot (".hack//Sign" would be a hidden folder) and a trailing dot
     * or space; runs of spaces become one. Null when nothing is left.
     */
    public static function filmFolderName(string $title, ?string $year): ?string
    {
        $name = str_replace('/', ' ', $title);
        $name = (string) preg_replace('/[:\\\\?*"<>|\x00-\x1F\x7F]/u', '', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = rtrim(ltrim(trim($name), '.'), '. ');
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        return $year === null ? $name : sprintf('%s (%s)', $name, $year);
    }

    /**
     * The series folders to suggest, by folder, most trusted first, the tracker error, if any, and the tracker node of
     * the anime itself (null when the tracker could not be read).
     *
     * @return array{0: array<string, array{source: string, anime: ?array{id: int, title: ?string}}>, 1: ?string, 2: ?TrackerAnimeNode}
     */
    private function seriesFolders(string $tracker, int $id, ?string $name, ?SeasonFolder $own): array
    {
        $candidates = [];
        $add = function (?string $folder, string $source, ?array $anime = null) use (&$candidates): void {
            if ($folder !== null && $folder !== '' && $folder !== '/' && !Path::isBasePath($this->tempFolder, $folder)) {
                $candidates[$folder] ??= ['source' => $source, 'anime' => $anime];
            }
        };

        // Series folders come only from season folders of the series library (a film folder is no series)
        if ($own !== null && $own->getLibrary() === Library::series) {
            $add(PlexmatchPlan::seriesFolderOf((string) $own->getFolder(), $this->tempFolder), self::SOURCE_CURRENT);
        }

        $error = null;
        try {
            [$chain, $error] = $this->seasonOne->chain($tracker, $id);
        } catch (\Throwable $e) {
            [$chain, $error] = [[], $e->getMessage()];
        }
        $node = $chain[$id] ?? null;
        unset($chain[$id]);
        if ($chain !== []) {
            $related = $this->seasonFolderRepository->findBy(['tracker' => $tracker, 'id' => array_keys($chain)]);
            // The latest parts first (unknown dates last), then by id: the closest prequel is the likeliest series
            usort($related, static function (SeasonFolder $a, SeasonFolder $b) use ($chain): int {
                $dateA = ($chain[$a->getId()] ?? null)?->getStartDate();
                $dateB = ($chain[$b->getId()] ?? null)?->getStartDate();

                return [$dateA === null, $dateB, $a->getId()] <=> [$dateB === null, $dateA, $b->getId()];
            });
            foreach ($related as $association) {
                if ($association->getLibrary() !== Library::series) {
                    continue;
                }
                // Not $node: that one is the anime itself, returned for the film folder
                /** @var ?TrackerAnimeNode $relatedNode */
                $relatedNode = $chain[$association->getId()] ?? null;
                $add(PlexmatchPlan::seriesFolderOf((string) $association->getFolder(), $this->tempFolder), self::SOURCE_RELATED,
                    ['id' => (int) $association->getId(), 'title' => $relatedNode?->getTitle()]);
            }
        }

        if ($name !== null) {
            $add($this->seriesFolderOfName($name), self::SOURCE_FILE_NAME);
        }

        return [$candidates, $error, $node];
    }

    /**
     * The series folder a provider name gives (see the class description): the folder named like the whole name, or
     * the folder named like it without its trailing season digits, compared exactly first and then ignoring case; or
     * a new folder named like the whole name.
     */
    private function seriesFolderOfName(string $name): ?string
    {
        $names = $this->scanner->listSubfolders(Library::series, '/') ?? [];
        $temp = ltrim($this->scanner->getTempFolder(), '/');
        $exact = [];
        $loose = [];
        foreach ($names as $folder) {
            if ($folder !== $temp) {
                $exact[$folder] = $folder;
                // The first one in natural order when several differ only by case
                $loose[mb_strtolower($folder)] ??= $folder;
            }
        }

        $wanted = [$name];
        foreach (self::seasonSplits($name) as [$base]) {
            $wanted[] = $base;
        }
        foreach ([[$exact, static fn(string $n): string => $n], [$loose, static fn(string $n): string => mb_strtolower($n)]] as [$folders, $key]) {
            foreach ($wanted as $candidate) {
                if (isset($folders[$key($candidate)])) {
                    return '/' . $folders[$key($candidate)];
                }
            }
        }

        // A new series folder: only a name the reorganizer would create
        return SeasonFolderReorganizer::folderNameError($name) === null ? '/' . $name : null;
    }

    /**
     * The ways to read the end of a name as a season number: the name without its last 1 or 2 digits (the shortest
     * first) and that number, when it is a season (not 0). "MobPsycho1003" -> [["MobPsycho100", 3], ["MobPsycho10", 3]];
     * "SteinsGate0" -> []; a year ("Show2024") never ends on a base named like the series.
     *
     * @return list<array{0: string, 1: int}>
     */
    private static function seasonSplits(string $name): array
    {
        if (!preg_match('/(\d+)$/', $name, $matches)) {
            return [];
        }
        $splits = [];
        for ($length = 1; $length <= min(2, strlen($matches[1])); $length++) {
            $base = rtrim(substr($name, 0, -$length), '_.- ');
            $season = (int) substr($name, -$length);
            if ($base !== '' && $season >= 1) {
                $splits[] = [$base, $season];
            }
        }

        return $splits;
    }

    /**
     * The season number the provider name gives in the series folder $seriesFolder, or null (case is ignored):
     * - the name is the series folder's name: season 1 (the provider names a first season without a number);
     * - the name without its trailing season digits is the series folder's name ("KuroMaid3" in "/KuroMaid"): them;
     * - the series folder comes from a season folder (the anime's own or an earlier part's) but has another name
     *   ("DrStone3" in "/Dr. Stone"): the last digit of the name, when it is not 0.
     */
    private function seasonInName(?string $name, string $seriesFolder, bool $fromAssociation): ?int
    {
        if ($name === null) {
            return null;
        }
        $series = mb_strtolower(substr($seriesFolder, strrpos($seriesFolder, '/') + 1));
        if (mb_strtolower($name) === $series) {
            return 1;
        }
        foreach (self::seasonSplits($name) as [$base, $season]) {
            if (mb_strtolower($base) === $series) {
                return $season;
            }
        }
        if ($fromAssociation && preg_match('/([1-9])$/', $name, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Offset of a "continue" after the episode $highest, and why it needs a check (null when it does not).
     *
     * @param bool $hasDownloads whether the anime has downloads (not refused), even without a numbered episode
     * @return array{0: int, 1: ?string}
     */
    private function continueOffset(int|float $highest, int|float|null $firstEpisode, bool $hasDownloads): array
    {
        $after = (int) floor($highest);
        if ($firstEpisode === null) {
            return [$after, $hasDownloads ? self::CONFIRM_NO_EPISODE_NUMBER : self::CONFIRM_NO_DOWNLOADS];
        }
        // The provider already numbers after the episodes in the folder
        if ($firstEpisode > $highest) {
            return [0, $firstEpisode == $after + 1 ? null : self::CONFIRM_FIRST_EPISODE];
        }

        return [$after, $firstEpisode == 1 ? null : self::CONFIRM_FIRST_EPISODE];
    }

    /**
     * The lowest provider episode number of the downloads, or null when none is a number.
     *
     * @param list<EpisodeDownload> $downloads
     */
    private function firstEpisode(array $downloads): int|float|null
    {
        $first = null;
        foreach ($downloads as $download) {
            $numbers = $this->calculator->parseEpisodes($download->getOriginalEpisode());
            if ($numbers !== [] && ($first === null || $numbers[0] < $first)) {
                $first = $numbers[0];
            }
        }

        return $first;
    }

    /**
     * The series name and the marker (lower case) of the provider file name of the first download (lowest id) that
     * has one: "KuroMaid3_Ep_01_SUB_ITA.mp4" -> ["KuroMaid3", "ep"].
     *
     * @param list<EpisodeDownload> $downloads ordered by id
     * @return array{0: ?string, 1: ?string}
     */
    private function providerName(array $downloads): array
    {
        foreach ($downloads as $download) {
            $parts = $this->calculator->parseFileName($download->getOriginalFile());
            $name = $parts === null ? '' : rtrim($parts->head, '_.- ');
            if ($name !== '') {
                return [$name, strtolower($parts->marker)];
            }
        }

        return [null, null];
    }

    /**
     * @return array{kind: string, folder: string, season: int, offset: int, after_episode: ?string, confirm: ?string, series_source: string}
     */
    private function suggestion(string $kind, string $folder, int $season, int $offset, ?string $afterEpisode, ?string $confirm, string $seriesSource): array
    {
        return [
            'kind' => $kind,
            'folder' => $folder,
            'season' => $season,
            'offset' => $offset,
            'after_episode' => $afterEpisode,
            'confirm' => $confirm,
            'series_source' => $seriesSource,
        ];
    }
}
