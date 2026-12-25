<?php

namespace App\AnimeBundle\Service;

use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\Reorganization\FolderEpisodeNumbers;

/**
 * The episodes missing from the season folders (see the bundle README, "Missing episodes"): the whole numbers between
 * the lowest and the highest known episode of a folder that it does not have, with the reason.
 *
 * An episode is known when a download of it completed once (whether its file is still there or not) or when a video file
 * of the folder has its number. Numbers are the ones of the folder, after the season folder offset, and the folder is
 * looked at as a whole: several anime may share it, told apart by their offsets.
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
        private EpisodeDownloadRepository $downloads,
        private FolderEpisodeNumbers      $folderNumbers,
        private LibraryScanner            $scanner,
        private EpisodeNumberCalculator   $calculator,
    ) {
    }

    /**
     * The gaps of every season folder of a tracker, for the season folders table: two queries whatever the number of
     * folders, and no disk access. From the records only, so a completed download counts as available even when its file
     * is gone, and a file without record is not seen: forSeason() looks at the disk too.
     *
     * @return array<int, SeasonGapsReport> by anime id; anime of the same folder have the same report
     */
    public function forTracker(string $tracker): array
    {
        $folders = [];
        foreach ($this->seasonFolders->findBy(['tracker' => $tracker]) as $season) {
            $folders[self::folderKey($season->getLibrary(), (string) $season->getFolder())][] = $season;
        }
        $records = [];
        foreach ($this->downloads->findSeasonFolderRecords($tracker) as $record) {
            $records[self::folderKey($record->library, (string) $record->folder)][] = $record;
        }

        $reports = [];
        foreach ($folders as $key => $seasons) {
            $report = $this->report($seasons, $records[$key] ?? [], null);
            foreach ($seasons as $season) {
                $reports[(int) $season->getId()] = $report;
            }
        }

        return $reports;
    }

    /**
     * The gaps of one season folder, from its records and its files. When the library cannot be read (an unmounted disk),
     * from the records only: every file would look missing.
     *
     * @param SeasonFolder $season
     * @param list<SeasonFolder> $shared the other season folders of the same tracker with exactly the same folder
     * @param array<int, int> $numEpisodes episodes of these anime in the cached list, by id (0 or absent: unknown)
     */
    public function forSeason(SeasonFolder $season, array $shared = [], array $numEpisodes = []): SeasonGapsReport
    {
        if ($this->skipped($season) !== null) {
            return $this->report([$season], [], null);
        }
        $library = $season->getLibrary();
        $folder = (string) $season->getFolder();
        $entries = $this->scanner->unreachableReason($library) === null ? $this->scanner->listFolder($library, $folder) ?? [] : null;

        return $this->report([$season, ...$shared], $this->downloads->findFolderRecords($library, $folder), $entries, $numEpisodes);
    }

    /**
     * @param non-empty-list<SeasonFolder> $seasons the season folders of one folder, of one tracker
     * @param list<LibraryRecord> $records every record of the folder
     * @param array<string, LibraryEntry>|null $entries the names of the folder, null when the disk was not read
     * @param array<int, int> $numEpisodes see forSeason()
     */
    private function report(array $seasons, array $records, ?array $entries, array $numEpisodes = []): SeasonGapsReport
    {
        $skipped = $this->skipped($seasons[0]);
        if ($skipped !== null) {
            return new SeasonGapsReport($skipped);
        }
        $tracker = $seasons[0]->getTracker();

        $known = [];      // number => true: between the lowest and the highest of these, the others are missing
        $available = [];  // number => true
        $explained = [];  // number => [reason, record]: why a number that has a download is not available
        $firstOf = [];    // anime id => its lowest known number
        $owned = [];      // file name => true
        foreach ($records as $record) {
            if ($record->isRejected()) {
                continue;
            }
            if ($record->file !== null) {
                $owned[$record->file] = true;
            }
            $numbers = $this->wholeNumbers($this->calculator->parsePlausibleEpisodes($record->episode));
            $reason = $this->reasonOf($record, $entries);
            foreach ($numbers as $number) {
                if ($reason === null) {
                    $available[$number] = true;
                } elseif (!isset($explained[$number]) || $reason->winsOver($explained[$number][0])) {
                    $explained[$number] = [$reason, $record];
                }
                // Removed on purpose: it stretches the range of the folder no more than a download that never completed
                if ($reason === null || ($reason !== MissingReason::removed && self::completedOnce($record))) {
                    $known[$number] = true;
                    if ($record->tracker === $tracker) {
                        $firstOf[$record->trackerId] = min($number, $firstOf[$record->trackerId] ?? $number);
                    }
                }
            }
        }
        foreach ($entries === null ? [] : $this->folderNumbers->withoutRecord($entries, $owned) as $file) {
            foreach ($this->wholeNumbers($file->numbers) as $number) {
                $available[$number] = true;
                $known[$number] = true;
            }
        }
        if ($known === []) {
            return new SeasonGapsReport(diskRead: $entries !== null);
        }

        $first = min(array_keys($known));
        $last = max(array_keys($known));
        $owners = self::sortedByStart($seasons, $firstOf);
        $rows = [];
        $previous = null;
        for ($number = $first; $number <= $last; $number++) {
            if (isset($available[$number])) {
                $previous = null;
                continue;
            }
            [$reason, $record] = $explained[$number] ?? [MissingReason::never_downloaded, null];
            $anime = $record !== null && $record->tracker === $tracker ? $record->trackerId : self::ownerOf($number, $owners, $firstOf);
            $key = [$reason, $record?->id, $anime];
            if ($previous === $key) {
                $rows[array_key_last($rows)][0][] = $number;
            } else {
                $rows[] = [[$number], $reason, $anime, $record];
                $previous = $key;
            }
        }

        $start = max(0, min(array_map(static fn(SeasonFolder $s): int => (int) $s->getEpisodeOffset(), $seasons))) + 1;
        $total = null;
        foreach ($seasons as $season) {
            if (($numEpisodes[$season->getId()] ?? 0) > 0) {
                $total = max($total ?? 0, (int) $season->getEpisodeOffset() + $numEpisodes[$season->getId()]);
            }
        }

        return new SeasonGapsReport(
            diskRead: $entries !== null,
            first: $first,
            last: $last,
            rows: array_map(static fn(array $row): MissingEpisodes => new MissingEpisodes($row[0], $row[1], $row[2], $row[3]?->id, $row[3]?->state), $rows),
            start: $start,
            total: $total,
        );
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
        if ($season->getLibrary() === Library::films) {
            return SeasonGapsReport::SKIPPED_FILM;
        }
        $temp = $this->scanner->getTempFolder();
        $folder = LibraryScanner::normalizeFolder((string) $season->getFolder());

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
     * The numbers that are episodes of a folder: no decimals, and none so high that the gap up to it would mean nothing.
     *
     * @param list<int|float> $numbers
     * @return list<int>
     */
    private function wholeNumbers(array $numbers): array
    {
        return array_values(array_filter($numbers, static fn(int|float $n): bool => is_int($n) && $n <= EpisodeNumberCalculator::MAX_EPISODE));
    }

    private static function folderKey(Library $library, string $folder): string
    {
        return $library->value . "\0" . $folder;
    }
}
