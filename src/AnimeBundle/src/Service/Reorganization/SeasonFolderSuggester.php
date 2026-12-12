<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\ListAnimeType;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Model\Tracker\TrackerAnimeNode;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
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
 *      The trailing digits are a season number only when the folder without them exists ("/Name" for season 3),
 *      trying the shortest digits first ("MobPsycho1002" -> "/MobPsycho100", season 2); otherwise the whole name is
 *      the series ("MobPsycho100"), an existing folder or a new one.
 * 2. For every series folder that exists, one suggestion per "Stagione N" folder in it:
 *    - "continue" when other numbers are already used there (FolderEpisodeNumbers: other anime's records, the
 *      removed ones included, and files without record; never the anime's own). With Y the highest of them, the
 *      offset is 0 when the first known provider episode of the anime is higher than Y (the provider continues the
 *      numbering), otherwise floor(Y) (a range counts with its end, "12.5" gives 12);
 *    - "existing" when nothing else is there: offset 0.
 *    Then a "new_season" folder: "Stagione 0" for an OVA, special or movie (file marker or tracker type), the season
 *    number of the file name when it names this series, else the season after the highest one.
 * 3. A series folder from the file name that does not exist gives a "new_series" folder: "/Name/Stagione 1" (or 0).
 *
 * A suggestion "needs confirmation" (the offset is a guess, "confirm" says why):
 * - "continue": the anime has no download yet, or its first known provider episode is neither 1 nor the episode
 *   right after Y;
 * - the others (offset 0): the first known provider episode is not 1.
 *
 * Tracker calls are network calls (cached for a day): never call this holding the library guard. A tracker error
 * leaves the related series folders out, and the file name still gives its suggestions.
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

    /** Season folders of a series folder: "Stagione 3", "Stagione 03" */
    private const string SEASON_REGEX = '/^Stagione\s*0*(\d+)$/i';

    /** File markers of the episodes that go in "Stagione 0" (lower case) */
    private const array SPECIAL_MARKERS = ['ova', 'special', 'movie'];

    /** At most this many season folders per series folder, the highest numbers first */
    public const int MAX_SEASONS = 12;

    private const array SPECIAL_TYPES = [ListAnimeType::ova, ListAnimeType::special, ListAnimeType::movie, ListAnimeType::tv_special];

    public function __construct(
        private EpisodeDownloadRepository $downloadRepository,
        private SeasonFolderRepository    $seasonFolderRepository,
        private ListAnimeRepository       $listAnimeRepository,
        private SeasonOneResolver         $seasonOne,
        private FolderEpisodeNumbers      $folderNumbers,
        private EpisodeNumberCalculator   $calculator,
        private LibraryScanner            $scanner,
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
     * }
     */
    public function suggest(string $tracker, int $id): array
    {
        $downloads = $this->downloadRepository->findSeriesDownloads($tracker, $id);
        $ownIds = array_values(array_filter(array_map(static fn(EpisodeDownload $d): ?int => $d->getId(), $downloads), static fn(?int $i): bool => $i !== null));
        $accepted = array_values(array_filter($downloads, static fn(EpisodeDownload $d): bool => !$d->getState()?->isRejected()));
        $firstEpisode = $this->firstEpisode($accepted);
        [$name, $marker] = $this->providerName($accepted);

        $payload = [
            'first_episode' => $firstEpisode === null ? null : $this->calculator->formatEpisodeString([$firstEpisode]),
            'provider_name' => $name,
            'series_folders' => [],
            'suggestions' => [],
            'tracker_error' => null,
            'unreachable' => $this->scanner->unreachableReason(),
        ];
        // An unmounted disk: no folder can be read, and no folder must look new
        if ($payload['unreachable'] !== null) {
            return $payload;
        }

        $type = $this->listAnimeRepository->findOneBy(['id' => $id, 'tracker' => $tracker])?->getMediaType();
        $special = ($marker !== null && in_array($marker, self::SPECIAL_MARKERS, true)) || in_array($type, self::SPECIAL_TYPES, true);

        [$candidates, $payload['tracker_error']] = $this->seriesFolders($tracker, $id, $name);
        // A folder of its own starts the numbering at 1: a first provider episode after 1 needs a look
        $startConfirm = $firstEpisode !== null && $firstEpisode != 1 ? self::CONFIRM_FIRST_EPISODE : null;

        $suggestions = [];
        foreach ($candidates as $folder => $candidate) {
            $seasonNames = $this->scanner->listSubfolders($folder);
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

            foreach (array_slice($seasons, 0, self::MAX_SEASONS, true) as $seasonName => $season) {
                $seasonFolder = Path::join($folder, (string) $seasonName);
                $highest = FolderEpisodeNumbers::highest($this->folderNumbers->taken($seasonFolder, $ownIds));
                if ($highest === null) {
                    $suggestions[] = $this->suggestion(self::KIND_EXISTING, $seasonFolder, $season, 0, null, $startConfirm, $candidate['source']);
                    continue;
                }
                [$offset, $confirm] = $this->continueOffset($highest, $firstEpisode);
                $suggestions[] = $this->suggestion(self::KIND_CONTINUE, $seasonFolder, $season, $offset, $this->calculator->formatEpisodeString([$highest]), $confirm, $candidate['source']);
            }

            $newSeason = $special ? 0 : ($this->seasonInName($name, $folder) ?? max([0, ...array_values($seasons)]) + 1);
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
     * The series folders to suggest, by folder, most trusted first, and the tracker error, if any.
     *
     * @return array{0: array<string, array{source: string, anime: ?array{id: int, title: ?string}}>, 1: ?string}
     */
    private function seriesFolders(string $tracker, int $id, ?string $name): array
    {
        $candidates = [];
        $add = function (?string $folder, string $source, ?array $anime = null) use (&$candidates): void {
            if ($folder !== null && $folder !== '' && $folder !== '/' && !Path::isBasePath($this->tempFolder, $folder)) {
                $candidates[$folder] ??= ['source' => $source, 'anime' => $anime];
            }
        };

        $own = $this->seasonFolderRepository->findFresh($tracker, $id);
        if ($own !== null) {
            $add(PlexmatchPlan::seriesFolderOf((string) $own->getFolder(), $this->tempFolder), self::SOURCE_CURRENT);
        }

        $error = null;
        try {
            [$chain, $error] = $this->seasonOne->chain($tracker, $id);
        } catch (\Throwable $e) {
            [$chain, $error] = [[], $e->getMessage()];
        }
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
                /** @var ?TrackerAnimeNode $node */
                $node = $chain[$association->getId()] ?? null;
                $add(PlexmatchPlan::seriesFolderOf((string) $association->getFolder(), $this->tempFolder), self::SOURCE_RELATED,
                    ['id' => (int) $association->getId(), 'title' => $node?->getTitle()]);
            }
        }

        if ($name !== null) {
            $add($this->seriesFolderOfName($name), self::SOURCE_FILE_NAME);
        }

        return [$candidates, $error];
    }

    /**
     * The series folder a provider name gives: the folder named like it, or the folder named like it without its
     * trailing digits (shortest digits first), or a new folder named like it.
     */
    private function seriesFolderOfName(string $name): ?string
    {
        $topFolders = array_flip($this->scanner->listSubfolders('/') ?? []);
        unset($topFolders[ltrim($this->scanner->getTempFolder(), '/')]);

        if (isset($topFolders[$name])) {
            return '/' . $name;
        }
        if (preg_match('/(\d+)$/', $name, $matches)) {
            for ($length = 1; $length <= strlen($matches[1]); $length++) {
                $base = rtrim(substr($name, 0, -$length), '_.- ');
                if ($base !== '' && isset($topFolders[$base])) {
                    return '/' . $base;
                }
            }
        }

        // A new series folder: only a name the reorganizer would create
        return SeasonFolderReorganizer::folderNameError($name) === null ? '/' . $name : null;
    }

    /**
     * The season number the provider name gives for the series folder $seriesFolder: its trailing digits, when the
     * name without them is the name of the series folder ("KuroMaid3" in "/KuroMaid": 3). Case is ignored.
     */
    private function seasonInName(?string $name, string $seriesFolder): ?int
    {
        if ($name === null || !preg_match('/(\d+)$/', $name, $matches)) {
            return null;
        }
        $series = mb_strtolower(substr($seriesFolder, strrpos($seriesFolder, '/') + 1));
        for ($length = 1; $length <= strlen($matches[1]); $length++) {
            if (mb_strtolower(rtrim(substr($name, 0, -$length), '_.- ')) === $series) {
                return (int) substr($name, -$length);
            }
        }

        return null;
    }

    /**
     * Offset of a "continue" after the episode $highest, and why it needs a check (null when it does not).
     *
     * @return array{0: int, 1: ?string}
     */
    private function continueOffset(int|float $highest, int|float|null $firstEpisode): array
    {
        $after = (int) floor($highest);
        if ($firstEpisode === null) {
            return [$after, self::CONFIRM_NO_DOWNLOADS];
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
