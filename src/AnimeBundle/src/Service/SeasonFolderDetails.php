<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the detail views show beyond the season folder record itself (see the bundle README, "Detail views"): the
 * title from the cached list, the other season folders of the same folder, the ".plexmatch" of the series folder, the
 * episodes missing from the folder and a summary of the downloads of the anime.
 *
 * Read-only and without the library guard: a ".plexmatch" written at the same moment may show its old content, which
 * the next opening corrects.
 */
readonly class SeasonFolderDetails
{
    /** Downloads listed in a summary (the latest ones); the counts cover all of them */
    public const int RECENT_DOWNLOADS = 50;

    public const string PLEXMATCH_PRESENT = 'present';
    public const string PLEXMATCH_MISSING = 'missing';
    /** The season folder has no series folder above it (library root or temp folder) */
    public const string PLEXMATCH_UNAVAILABLE = 'unavailable';
    /** The library cannot be read (disk not mounted): nothing is known about the file */
    public const string PLEXMATCH_UNREACHABLE = 'unreachable';
    /** A film (films library): Plex finds it by its "Title (Year)" folder, no .plexmatch is used */
    public const string PLEXMATCH_NOT_USED = 'not_used';

    public function __construct(
        private SeasonFolderRepository    $seasonFolders,
        private ListAnimeRepository       $listAnime,
        private EpisodeDownloadRepository $downloads,
        private LibraryFiles              $files,
        private LibraryScanner            $scanner,
        private SeasonGaps                $gaps,
        #[Autowire(param: 'anime.temp_folder')]
        private string                    $tempFolder,
    ) {
    }

    /**
     * Details of the season folder of $tracker/$id, or null when the anime has none.
     *
     * @return array{season: SeasonFolder, title: ?string, shared: list<array{id: int, title: ?string, episode_offset: int}>, plexmatch: array{folder: ?string, status: string, content: ?string}, missing: array, downloads: array}|null
     */
    public function details(string $tracker, int $id): ?array
    {
        $season = $this->seasonFolders->findOneBy(['tracker' => $tracker, 'id' => $id]);
        if ($season === null) {
            return null;
        }
        $shared = $this->shared($season);
        $listed = $this->listed($season, $shared);

        return [
            'season' => $season,
            'title' => ($listed[$season->getId()] ?? null)?->getTitle(),
            'shared' => array_map(static fn(SeasonFolder $other): array => [
                'id' => (int) $other->getId(),
                'title' => ($listed[$other->getId()] ?? null)?->getTitle(),
                'episode_offset' => (int) $other->getEpisodeOffset(),
            ], $shared),
            'plexmatch' => $season->getLibrary() === Library::films
                ? ['folder' => null, 'status' => self::PLEXMATCH_NOT_USED, 'content' => null]
                : $this->plexmatch((string) $season->getFolder()),
            'missing' => $this->gaps->forSeason($season, $shared, $listed)->toArray(),
            // Only the downloads the season folder applies to: the ones whose trigger tracker is this anime
            'downloads' => $this->downloadsSummary($tracker, $id, true),
        ];
    }

    /**
     * The missing episodes of one anime (see SeasonGaps), with or without season folder: only its own ones when others
     * share the folder. Null when the anime has no season folder and is not in the cached list.
     */
    public function animeGaps(string $tracker, int $id): ?SeasonGapsReport
    {
        $season = $this->seasonFolders->findOneBy(['tracker' => $tracker, 'id' => $id]);
        if ($season === null) {
            $anime = $this->listAnime->findOneBy(['tracker' => $tracker, 'id' => $id]);

            return $anime === null ? null : $this->gaps->forAnime($anime);
        }
        $shared = $this->shared($season);

        return $this->gaps->forSeason($season, $shared, $this->listed($season, $shared))->of($id);
    }

    /**
     * How many downloads of the anime are in each state, and the latest ones.
     *
     * @param bool $triggerOnly true: the downloads whose trigger tracker is the anime; false: every download that has a
     *                          tracker row for it (the anime detail: downloads triggered by another tracker count too)
     * @return array{total: int, by_state: array<string, int>, recent: list<array>, limit: int}
     */
    public function downloadsSummary(string $tracker, int $id, bool $triggerOnly): array
    {
        $counts = $this->downloads->countSeriesDownloadsByState($tracker, $id, $triggerOnly);
        $recent = array_map(static function (array $row): array {
            if ($row['state'] instanceof EpisodeDownloadState) {
                $row['state'] = $row['state']->value;
            }

            return $row;
        }, $this->downloads->findRecentSeriesDownloads($tracker, $id, $triggerOnly, self::RECENT_DOWNLOADS));

        return [
            'total' => array_sum($counts),
            'by_state' => $counts,
            'recent' => $recent,
            'limit' => self::RECENT_DOWNLOADS,
        ];
    }

    /**
     * @return array{folder: ?string, status: string, content: ?string}
     */
    private function plexmatch(string $seasonFolder): array
    {
        $seriesFolder = PlexmatchPlan::seriesFolderOf($seasonFolder, $this->tempFolder);
        if ($seriesFolder === null) {
            return ['folder' => null, 'status' => self::PLEXMATCH_UNAVAILABLE, 'content' => null];
        }
        // read() answers null both for a missing file and for an unmounted disk: the library is checked first
        if ($this->scanner->unreachableReason(Library::series) !== null) {
            return ['folder' => $seriesFolder, 'status' => self::PLEXMATCH_UNREACHABLE, 'content' => null];
        }
        $content = $this->files->read(Library::series, $seriesFolder, PlexmatchPlan::FILE_NAME);

        return [
            'folder' => $seriesFolder,
            'status' => $content === null ? self::PLEXMATCH_MISSING : self::PLEXMATCH_PRESENT,
            'content' => $content,
        ];
    }

    /**
     * The other season folders of the same tracker with exactly the same folder, by offset then id.
     *
     * @return list<SeasonFolder>
     */
    private function shared(SeasonFolder $season): array
    {
        $folder = (string) $season->getFolder();
        // The collation ignores case, the filesystem does not: only the exact same folder is shared
        $shared = array_values(array_filter(
            $this->seasonFolders->findBy(['tracker' => $season->getTracker(), 'library' => $season->getLibrary(), 'folder' => $folder]),
            static fn(SeasonFolder $other): bool => $other->getId() !== $season->getId() && $other->getFolder() === $folder,
        ));
        usort($shared, static fn(SeasonFolder $a, SeasonFolder $b): int => [(int) $a->getEpisodeOffset(), $a->getId()] <=> [(int) $b->getEpisodeOffset(), $b->getId()]);

        return $shared;
    }

    /**
     * The anime of these season folders that are in the cached list, by id.
     *
     * @param list<SeasonFolder> $shared
     * @return array<int, ListAnime>
     */
    private function listed(SeasonFolder $season, array $shared): array
    {
        $ids = array_map(static fn(SeasonFolder $s): ?int => $s->getId(), [$season, ...$shared]);
        $listed = [];
        foreach ($this->listAnime->findBy(['tracker' => $season->getTracker(), 'id' => $ids]) as $anime) {
            $listed[$anime->getId()] = $anime;
        }

        return $listed;
    }
}
