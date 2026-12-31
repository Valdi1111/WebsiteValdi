<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Model\ListAnimeAiringStatus;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ListAnimeType;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;

/**
 * The missing episodes of the season folders, and of the anime of the list without one (see the bundle README, "Missing
 * episodes"): the whole numbers that a folder should have and does not, with the reason.
 *
 * A folder should have every episode from its first one (the one after the lowest offset) to the last one of its anime (the
 * total of the cached list). Up to the highest episode with a download, an episode is certainly out. After it, it counts
 * as missing only when its anime has finished airing.
 *
 * Numbers are the ones of the folder, after the season folder offset, and the folder is looked at as a whole: several
 * anime may share it, told apart by their offsets. An anime without season folder is looked at by itself, with the
 * numbers of the provider, wherever its downloads are.
 *
 * Left out: films (also in parts) and the temp folder, whose files have no numbering of their own to follow; refused
 * downloads (they never had a file); decimals (12.5) and texts ("OVA"), which are between two episodes, not one of them.
 *
 * Read-only and without the library guard: a download that ends at the same moment may still show as missing.
 */
readonly class SeasonGaps
{
    public function __construct(
        private SeasonFolderRepository    $seasonFolders,
        private ListAnimeRepository       $listAnime,
        private EpisodeDownloadRepository $downloads,
        private FolderEpisodeNumbers      $folderNumbers,
        private LibraryScanner            $scanner,
        private EpisodeNumberCalculator   $calculator,
    ) {
    }

    /**
     * The gaps of every season folder of a tracker, for the season folders table: three queries whatever the number of
     * folders. Without $readDisk, from the records only: a completed download counts as available even when its file is
     * gone, and a file without record is not seen. With it, the folders are read too, as in forSeason().
     *
     * @return array<int, SeasonGapsReport> by anime id; anime of the same folder have the same report
     */
    public function forTracker(string $tracker, bool $readDisk = false): array
    {
        $seasons = $this->seasonFolders->findBy(['tracker' => $tracker]);

        return $seasons === [] ? [] : $this->folderReports($seasons, self::byFolder($this->downloads->findSeasonFolderRecords($tracker)), $this->listed($tracker, $seasons), $readDisk);
    }

    /**
     * The gaps of every anime of the cached list with one of these statuses, with or without season folder, for the
     * anime list: only the episodes of the anime itself. Five queries whatever the number of anime, and $readDisk as in
     * forTracker(): with it, the gaps are the ones of the detail of each anime.
     *
     * @param list<ListAnimeStatus> $statuses
     * @return array<int, SeasonGapsReport> by anime id
     */
    public function forList(string $tracker, array $statuses, bool $readDisk = false): array
    {
        $seasons = $this->seasonFolders->findBy(['tracker' => $tracker]);
        $records = [];
        foreach ($this->downloads->findLibraryRecords() as $record) {
            $records[$record->id] = $record;
        }
        $byFolder = self::byFolder($records);
        $ofFolders = $this->folderReports($seasons, $byFolder, $this->listed($tracker, $seasons), $readDisk);
        $idsByAnime = $this->downloads->findIdsByAnime($tracker);

        $reports = [];
        foreach ($this->listAnime->findBy(['tracker' => $tracker, 'status' => $statuses]) as $anime) {
            $id = $anime->getId();
            $reports[$id] = isset($ofFolders[$id])
                ? $ofFolders[$id]->of($id)
                : $this->animeReport($anime, array_values(array_intersect_key($records, array_flip($idsByAnime[$id] ?? []))), $readDisk, $byFolder);
        }

        return $reports;
    }

    /**
     * The gaps of one season folder, from its records and its files. When the library cannot be read (an unmounted disk),
     * from the records only: every file would look missing.
     *
     * @param SeasonFolder $season
     * @param list<SeasonFolder> $shared the other season folders of the same tracker with exactly the same folder
     * @param array<int, ListAnime> $listed these anime in the cached list, by id (absent: not in the list)
     */
    public function forSeason(SeasonFolder $season, array $shared = [], array $listed = []): SeasonGapsReport
    {
        if ($this->skipped($season) !== null) {
            return $this->folderReport([$season], [], null, []);
        }
        $library = $season->getLibrary();
        $folder = (string) $season->getFolder();

        return $this->folderReport([$season, ...$shared], $this->downloads->findFolderRecords($library, $folder), $this->entries($library, $folder), $listed);
    }

    /**
     * The gaps of an anime of the cached list without season folder, from its downloads, their files and the files
     * without record next to them.
     */
    public function forAnime(ListAnime $anime): SeasonGapsReport
    {
        $ids = $this->downloads->findIdsByAnime($anime->getTracker(), $anime->getId())[$anime->getId()] ?? [];

        return $this->animeReport($anime, $ids === [] ? [] : $this->downloads->findRecords($ids), true);
    }

    /**
     * @param list<SeasonFolder> $seasons every season folder of one tracker
     * @param array<string, list<LibraryRecord>> $recordsOf at least every record of their folders, by folderKey()
     * @param array<int, ListAnime> $listed
     * @return array<int, SeasonGapsReport> by anime id
     */
    private function folderReports(array $seasons, array $recordsOf, array $listed, bool $readDisk): array
    {
        $folders = [];
        foreach ($seasons as $season) {
            $folders[self::folderKey($season->getLibrary(), (string) $season->getFolder())][] = $season;
        }

        $reports = [];
        foreach ($folders as $key => $shared) {
            $entries = $readDisk ? $this->entries($shared[0]->getLibrary(), (string) $shared[0]->getFolder()) : null;
            $report = $this->folderReport($shared, $recordsOf[$key] ?? [], $entries, $listed);
            foreach ($shared as $season) {
                $reports[(int) $season->getId()] = $report;
            }
        }

        return $reports;
    }

    /**
     * @param non-empty-list<SeasonFolder> $seasons the season folders of one folder, of one tracker
     * @param list<LibraryRecord> $records every record of the folder
     * @param array<string, LibraryEntry>|null $entries the names of the folder, null when the disk was not read
     * @param array<int, ListAnime> $listed
     */
    private function folderReport(array $seasons, array $records, ?array $entries, array $listed): SeasonGapsReport
    {
        $skipped = $this->skipped($seasons[0]);
        if ($skipped !== null) {
            return new SeasonGapsReport($skipped);
        }

        $episodes = [];
        $owned = []; // file name => true
        foreach ($records as $record) {
            if ($record->isRejected()) {
                continue;
            }
            if ($record->file !== null) {
                $owned[$record->file] = true;
            }
            $episodes[] = [$record, $this->numbersOf($record->episode), $this->reasonOf($record, $entries), $record->tracker === $seasons[0]->getTracker() ? $record->trackerId : null];
        }
        $files = [];
        foreach ($entries === null ? [] : $this->folderNumbers->withoutRecord($entries, $owned) as $file) {
            array_push($files, ...$this->wholeNumbers($file->numbers));
        }

        return $this->report($seasons, $episodes, $files, $listed, $entries !== null);
    }

    /**
     * An anime without season folder is like one with a season folder of its own and offset 0. Its downloads have the
     * numbers of the provider: the ones of a deleted season folder may still have its offset in their episode.
     *
     * @param list<LibraryRecord> $records every download of the anime
     * @param array<string, list<LibraryRecord>>|null $recordsOf every record of the library by folderKey(), when the caller has
     *        them; null: the ones of a folder are read when they are needed
     */
    private function animeReport(ListAnime $anime, array $records, bool $readDisk, ?array $recordsOf = null): SeasonGapsReport
    {
        if ($anime->getMediaType() === ListAnimeType::movie) {
            return new SeasonGapsReport(SeasonGapsReport::SKIPPED_FILM);
        }
        $entries = [];
        $episodes = [];
        foreach ($records as $record) {
            if ($record->isRejected()) {
                continue;
            }
            $folder = (string) $record->folder;
            $key = self::folderKey($record->library, $folder);
            $entries[$key] ??= $readDisk ? $this->entries($record->library, $folder) : null;
            $episodes[] = [$record, $this->numbersOf($record->originalEpisode ?? $record->episode), $this->reasonOf($record, $entries[$key]), $anime->getId()];
        }
        $files = $readDisk ? $this->filesNextTo($episodes, $entries, $anime->getNumEpisodes() ?? 0, $recordsOf) : [];
        $season = new SeasonFolder()->setId($anime->getId())->setTracker($anime->getTracker())->setEpisodeOffset(0);

        return $this->report([$season], $episodes, $files, [$anime->getId() => $anime], $readDisk && $this->scanner->unreachableReason(Library::series) === null);
    }

    /**
     * The files without record in the folders of the downloads of an anime without season folder (episodes added by hand),
     * with the numbers of the provider. The latest download of a folder says its offset. The folder may have other seasons
     * too, so only the numbers that the anime can have are taken.
     *
     * @param list<array{0: LibraryRecord, 1: list<int>, 2: ?MissingReason, 3: ?int}> $downloads see report()
     * @param array<string, array<string, LibraryEntry>|null> $entries the names of their folders, by folderKey()
     * @param array<string, list<LibraryRecord>>|null $recordsOf see animeReport()
     * @return list<int>
     */
    private function filesNextTo(array $downloads, array $entries, int $total, ?array $recordsOf): array
    {
        $known = array_merge(...array_column($downloads, 1));
        $folders = []; // folder key => [library, folder, offset]
        foreach ($downloads as [$record, $numbers]) {
            $inFolder = $this->numbersOf($record->episode);
            if ($numbers !== [] && $inFolder !== [] && $this->skippedFolder($record->library, (string) $record->folder) === null) {
                $folders[self::folderKey($record->library, (string) $record->folder)] = [$record->library, (string) $record->folder, $inFolder[0] - $numbers[0]];
            }
        }
        if ($folders === []) {
            return [];
        }

        $first = self::firstEpisode(0, $total, min($known), max($known));
        $last = max($total, ...$known);
        $files = [];
        foreach ($folders as $key => [$library, $folder, $offset]) {
            if ($entries[$key] === null) {
                continue;
            }
            $owned = [];
            foreach ($recordsOf === null ? $this->downloads->findFolderRecords($library, $folder) : $recordsOf[$key] ?? [] as $record) {
                if (!$record->isRejected() && $record->file !== null) {
                    $owned[$record->file] = true;
                }
            }
            foreach ($this->folderNumbers->withoutRecord($entries[$key], $owned) as $file) {
                foreach ($this->wholeNumbers($file->numbers) as $number) {
                    if ($number - $offset >= $first && $number - $offset <= $last) {
                        $files[] = $number - $offset;
                    }
                }
            }
        }

        return $files;
    }

    /**
     * @param non-empty-list<SeasonFolder> $seasons the anime that share the numbers, with their offsets
     * @param list<array{0: LibraryRecord, 1: list<int>, 2: ?MissingReason, 3: ?int}> $downloads each with its numbers, why
     *        they are not available (null: they are) and its anime (null: the offsets tell)
     * @param list<int> $files the numbers of the files without record
     * @param array<int, ListAnime> $listed
     */
    private function report(array $seasons, array $downloads, array $files, array $listed, bool $diskRead): SeasonGapsReport
    {
        $known = [];      // number => true: downloaded once, or in a file
        $available = [];  // number => true
        $explained = [];  // number => [reason, record, anime]: why a number that has a download is not available
        $firstOf = [];    // anime id => its lowest number
        $lastOf = [];     // anime id => its highest number
        foreach ($downloads as [$record, $numbers, $reason, $animeId]) {
            foreach ($numbers as $number) {
                if ($reason === null) {
                    $available[$number] = true;
                } elseif (!isset($explained[$number]) || $reason->winsOver($explained[$number][0])) {
                    $explained[$number] = [$reason, $record, $animeId];
                }
                if ($reason === null || ($reason !== MissingReason::removed && self::completedOnce($record))) {
                    $known[$number] = true;
                }
                if ($animeId !== null) {
                    $firstOf[$animeId] = min($number, $firstOf[$animeId] ?? $number);
                    $lastOf[$animeId] = max($number, $lastOf[$animeId] ?? $number);
                }
            }
        }
        $owners = self::sortedByStart($seasons, $firstOf);
        foreach ($files as $number) {
            $available[$number] = true;
            $known[$number] = true;
            $animeId = self::ownerOf($number, $owners, $firstOf);
            if ($animeId !== null) {
                $firstOf[$animeId] = min($number, $firstOf[$animeId] ?? $number);
                $lastOf[$animeId] = max($number, $lastOf[$animeId] ?? $number);
            }
        }

        $starts = []; // the first episode each anime should have
        $ends = [];   // anime id => its last one, when the list knows it
        foreach ($seasons as $season) {
            $id = (int) $season->getId();
            $offset = max(0, (int) $season->getEpisodeOffset());
            $total = ($listed[$id] ?? null)?->getNumEpisodes() ?? 0;
            $starts[] = isset($lastOf[$id]) ? self::firstEpisode($offset, $total, $firstOf[$id], $lastOf[$id]) : $offset + 1;
            if ($total > 0 && ($lastOf[$id] ?? 0) <= $offset + $total) {
                $ends[$id] = $offset + $total;
            }
        }

        $first = $known === [] ? null : min(array_keys($known));
        // An episode with a download is out, also when it failed or was removed, and so are the ones before it
        $lastOut = max([0, ...array_keys($known), ...array_keys($explained)]);
        $rows = [];
        $previous = null;
        for ($number = min([...$starts, $first ?? $starts[0]]), $end = max([$lastOut, ...$ends]); $number <= $end; $number++) {
            if (isset($available[$number])) {
                $previous = null;
                continue;
            }
            [$reason, $record, $anime] = $explained[$number] ?? [MissingReason::never_downloaded, null, null];
            $anime ??= self::ownerOf($number, $owners, $firstOf);
            if ($number > $lastOut) {
                if ($anime === null || $number > ($ends[$anime] ?? 0)) {
                    // Between the last episode of an anime and the first one of the next
                    $previous = null;
                    continue;
                }
                if (($listed[$anime] ?? null)?->getAiringStatus() !== ListAnimeAiringStatus::finished_airing) {
                    $reason = MissingReason::not_out;
                }
            }
            $key = [$reason, $record?->id, $anime];
            if ($previous === $key) {
                $rows[array_key_last($rows)][0][] = $number;
            } else {
                $rows[] = [[$number], $reason, $anime, $record];
                $previous = $key;
            }
        }

        return new SeasonGapsReport(
            diskRead: $diskRead,
            first: $first,
            last: $known === [] ? null : max(array_keys($known)),
            rows: array_map(static fn(array $row): MissingEpisodes => new MissingEpisodes($row[0], $row[1], $row[2], $row[3]?->id, $row[3]?->state), $rows),
        );
    }

    /**
     * The first episode an anime should have: the one after its offset. An episode above its total says that the provider
     * counts more episodes than the list, or continues the numbering of an earlier part. The anime then starts as low as
     * its total allows, or at its lowest known episode when that one is above the total too.
     *
     * @param int $total 0 when the list does not know it
     * @param int $lowest its lowest known episode
     * @param int $highest its highest one
     */
    public static function firstEpisode(int $offset, int $total, int $lowest, int $highest): int
    {
        return match (true) {
            $total === 0 || $highest <= $offset + $total => $offset + 1,
            $lowest > $offset + $total => $lowest,
            default => $highest - $total + 1,
        };
    }

    /**
     * The anime of these season folders that are in the cached list, by id.
     *
     * @param list<SeasonFolder> $seasons
     * @return array<int, ListAnime>
     */
    private function listed(string $tracker, array $seasons): array
    {
        $listed = [];
        foreach ($this->listAnime->findBy(['tracker' => $tracker, 'id' => array_map(static fn(SeasonFolder $s): ?int => $s->getId(), $seasons)]) as $anime) {
            $listed[$anime->getId()] = $anime;
        }

        return $listed;
    }

    /**
     * The names of a folder; null when the library cannot be read.
     *
     * @return array<string, LibraryEntry>|null
     */
    private function entries(Library $library, string $folder): ?array
    {
        return $this->scanner->unreachableReason($library) === null ? $this->scanner->listFolder($library, $folder) ?? [] : null;
    }

    /**
     * Why the episodes of a download are not available, or null when they are.
     *
     * @param array<string, LibraryEntry>|null $entries null: the disk was not read, a download that completed once is
     *                                                  taken as available (also while it is downloaded again: the old
     *                                                  file stays until the new one is complete)
     */
    private function reasonOf(LibraryRecord $record, ?array $entries): ?MissingReason
    {
        $available = $entries === null
            ? $record->removedAt === null && self::completedOnce($record)
            : $record->file !== null && $this->scanner->fileStatus($entries, $record->id, $record->file) === LibraryFileStatus::present;

        return match (true) {
            $available => null,
            $record->state === EpisodeDownloadState::created, $record->state === EpisodeDownloadState::downloading => MissingReason::in_progress,
            // The mark stays on a failed redownload: the episode is still gone on purpose
            $record->removedAt !== null => MissingReason::removed,
            $record->state->isError() => MissingReason::failed,
            // A cancelled redownload leaves the episode as it was before it: downloaded, without its file
            $record->state === EpisodeDownloadState::cancelled && !$record->hasCompletedAttempt => MissingReason::cancelled,
            default => MissingReason::file_missing,
        };
    }

    /**
     * Whether the file of a download was in the library at least once.
     */
    private static function completedOnce(LibraryRecord $record): bool
    {
        return $record->state === EpisodeDownloadState::completed || $record->hasCompletedAttempt;
    }

    /**
     * Why the folder of a season folder is not looked at (SeasonGapsReport::SKIPPED_*), or null when it is.
     */
    private function skipped(SeasonFolder $season): ?string
    {
        return $this->skippedFolder($season->getLibrary(), (string) $season->getFolder());
    }

    /**
     * skipped() for a folder that may be of no season folder.
     */
    private function skippedFolder(Library $library, string $folder): ?string
    {
        if ($library === Library::films) {
            return SeasonGapsReport::SKIPPED_FILM;
        }
        $temp = $this->scanner->getTempFolder();
        $folder = LibraryScanner::normalizeFolder($folder);

        return $folder === $temp || str_starts_with($folder, $temp . '/') ? SeasonGapsReport::SKIPPED_TEMP : null;
    }

    /**
     * The season folders of a folder in the order their episodes start: by offset, then by lowest known episode (two anime
     * have the same offset when the provider itself continues the numbering of the first one in the second).
     *
     * @param list<SeasonFolder> $seasons
     * @param array<int, int> $firstOf
     * @return list<SeasonFolder>
     */
    private static function sortedByStart(array $seasons, array $firstOf): array
    {
        $key = static fn(SeasonFolder $s): array => [(int) $s->getEpisodeOffset(), $firstOf[$s->getId()] ?? PHP_INT_MAX, $s->getId()];
        usort($seasons, static fn(SeasonFolder $a, SeasonFolder $b): int => $key($a) <=> $key($b));

        return $seasons;
    }

    /**
     * The anime an episode without download belongs to: the last one whose episodes start at or before it. Episode
     * "offset + 1" is the first one of an anime; with equal offsets, it is its lowest known episode.
     *
     * @param list<SeasonFolder> $seasons in the order of sortedByStart()
     * @param array<int, int> $firstOf lowest known episode of each anime
     */
    private static function ownerOf(int $number, array $seasons, array $firstOf): ?int
    {
        $owner = null;
        foreach ($seasons as $season) {
            $offset = (int) $season->getEpisodeOffset();
            if ($offset >= $number) {
                break;
            }
            $startsLater = ($firstOf[$season->getId()] ?? PHP_INT_MAX) > $number;
            if ($owner === null || (int) $owner->getEpisodeOffset() !== $offset || !$startsLater) {
                $owner = $season;
            }
        }

        return $owner?->getId();
    }

    /**
     * @return list<int>
     */
    private function numbersOf(?string $episode): array
    {
        return $this->wholeNumbers($this->calculator->parsePlausibleEpisodes($episode));
    }

    /**
     * The numbers that are episodes of a folder: no decimals, and none so high that the gap up to it would mean nothing.
     *
     * @param list<int|float> $numbers
     * @return list<int>
     */
    private function wholeNumbers(array $numbers): array
    {
        return array_values(array_filter($numbers, static fn(int|float $n): bool => is_int($n) && $n <= EpisodeNumberCalculator::MAX_EPISODE));
    }

    /**
     * @param iterable<LibraryRecord> $records
     * @return array<string, list<LibraryRecord>> by folderKey()
     */
    private static function byFolder(iterable $records): array
    {
        $recordsOf = [];
        foreach ($records as $record) {
            $recordsOf[self::folderKey($record->library, (string) $record->folder)][] = $record;
        }

        return $recordsOf;
    }

    private static function folderKey(Library $library, string $folder): string
    {
        return $library->value . "\0" . $folder;
    }
}
