<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\LibraryCandidate;
use App\AnimeBundle\Model\Library\LibraryCheckEntry;
use App\AnimeBundle\Model\Library\LibraryCheckReport;
use App\AnimeBundle\Model\Library\LibraryCheckSeries;
use App\AnimeBundle\Model\Library\LibraryCheckStatus;
use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryIssueClass;
use App\AnimeBundle\Model\Library\LibraryListing;
use App\AnimeBundle\Model\Library\LibraryRecord;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\EpisodeNumberCalculator;

/**
 * Read-only check of the anime library: compares the download records with the files on disk, series by series, and
 * explains what it finds. It never writes anything (no file, no record).
 *
 * It runs outside the library guard (a snapshot: whoever fixes something checks again under the guard) and never
 * probes the download locks. See the "Library check" section of the bundle README for the classes and the rules.
 */
class AnimeLibraryChecker
{
    /** The largest offset the season folder drawer accepts */
    private const int MAX_OFFSET = 10000;
    /** Names listed at most in an "unowned_files" note */
    private const int MAX_NOTE_NAMES = 20;
    private const array TRACKER_LABELS = ['myanimelist' => 'MyAnimeList', 'anilist' => 'AniList'];

    public function __construct(
        private readonly EpisodeDownloadRepository       $downloadRepository,
        private readonly SeasonFolderRepository          $seasonFolderRepository,
        private readonly ListAnimeRepository             $listAnimeRepository,
        private readonly SeasonFolderOperationRepository $operationRepository,
        private readonly LibraryScanner                  $scanner,
        private readonly EpisodeNumberCalculator         $calculator,
    ) {
    }

    /**
     * @param string|null $tracker only the series of this tracker
     * @param int|null $trackerId only this anime (with $tracker)
     */
    public function check(?string $tracker = null, ?int $trackerId = null): LibraryCheckReport
    {
        $start = hrtime(true);
        $checkedAt = new \DateTimeImmutable();

        $reason = $this->scanner->unreachableReason();
        if ($reason !== null) {
            return new LibraryCheckReport(LibraryCheckStatus::library_unreachable, $reason, $checkedAt, $this->elapsed($start));
        }
        $pending = $this->operationRepository->findPending();
        if ($pending !== null) {
            return new LibraryCheckReport(LibraryCheckStatus::operation_pending, sprintf(
                'Season folder operation #%d (%s %s #%d) was interrupted: run its recovery from the Season Folders page first. Until then some files are at temporary names.',
                $pending->getId(), $pending->getKind()->value, $pending->getTracker(), $pending->getTrackerId(),
            ), $checkedAt, $this->elapsed($start));
        }

        $listing = $this->scanner->scan();
        $records = $this->downloadRepository->findLibraryRecords();

        // Files used by a record (byte for byte: the database collation ignores case, the filesystem does not)
        $owned = [];
        foreach ($records as $record) {
            if (!$record->isRejected() && $record->folder !== null && $record->file !== null) {
                $owned[LibraryScanner::normalizeFolder($record->folder)][$record->file][] = $record->id;
            }
        }

        // Video files with no record, indexed by name scheme (the name without its episode number)
        $unowned = [];
        $byScheme = [];
        $unownedCount = 0;
        foreach ($listing->folders() as $folder => $entries) {
            foreach ($entries as $name => $entry) {
                $name = (string) $name;
                if (!$this->isUnownedVideo($folder, $name, $entry, $entries, $owned)) {
                    continue;
                }
                $unowned[$folder][$name] = $entry;
                $unownedCount++;
                $parsed = $this->calculator->parseFileName($name);
                if ($parsed !== null) {
                    $byScheme[$parsed->scheme()][] = [$folder, $name, $entry, $parsed->number];
                }
            }
        }

        $seasons = [];
        foreach ($this->seasonFolderRepository->findAll() as $season) {
            $seasons[$season->getTracker() . ':' . $season->getId()] = $season;
        }
        $titles = $this->listAnimeRepository->findTitles();

        $groups = [];
        foreach ($records as $record) {
            if ($tracker !== null && ($record->tracker !== $tracker || ($trackerId !== null && $record->trackerId !== $trackerId))) {
                continue;
            }
            $groups[$record->seriesKey()][] = $record;
        }

        $checked = [];
        $candidates = [];
        foreach ($groups as $key => $group) {
            $checked[] = $this->checkSeries((string) $key, $group, $seasons[(string) $key] ?? null, $titles, $listing, $owned, $unowned, $byScheme);
            foreach (end($checked)[1] as $entry) {
                foreach ($entry->getCandidates() as $candidate) {
                    $candidates[$candidate->folder . "\0" . $candidate->file] = true;
                }
            }
        }

        $reported = [];
        foreach ($checked as [$series, $entries, $association, $currentFolder]) {
            // After every series: the candidates of another series (its part 2 moved here) are not "unowned" news
            $this->noteUnownedFiles($series, $unowned, $candidates, $association, $currentFolder);
            if ($series->isReported()) {
                $reported[] = $series;
            }
        }
        usort($reported, static fn(LibraryCheckSeries $a, LibraryCheckSeries $b): int => strnatcasecmp($a->title, $b->title) ?: strcmp($a->key, $b->key));

        return new LibraryCheckReport(
            LibraryCheckStatus::ok,
            null,
            $checkedAt,
            $this->elapsed($start),
            $listing->folderCount(),
            $listing->fileCount(),
            $unownedCount,
            array_sum(array_map('count', $groups)),
            count($groups),
            $reported,
        );
    }

    /**
     * @param list<LibraryRecord> $records
     * @param array<string, string> $titles
     * @param array<string, array<string, list<int>>> $owned
     * @param array<string, array<string, LibraryEntry>> $unowned
     * @param array<string, list<array{0: string, 1: string, 2: LibraryEntry, 3: string}>> $byScheme
     * @return array{0: LibraryCheckSeries, 1: array<int, LibraryCheckEntry>, 2: ?SeasonFolder, 3: string} the series,
     *         its entries, its season folder and the folder its downloads go to (for the notes made after every series)
     */
    private function checkSeries(string $key, array $records, ?SeasonFolder $association, array $titles, LibraryListing $listing, array $owned, array $unowned, array $byScheme): array
    {
        $first = $records[0];
        $inList = $first->tracker !== null && isset($titles[$key]);
        $title = match (true) {
            $inList => $titles[$key],
            $first->tracker !== null => sprintf('%s #%d (not in list)', self::TRACKER_LABELS[$first->tracker] ?? $first->tracker, $first->trackerId),
            default => LibraryRecord::animePage($first->episodeUrl),
        };
        $currentFolder = $association !== null ? LibraryScanner::normalizeFolder((string) $association->getFolder()) : $this->scanner->getTempFolder();
        $currentOffset = $association !== null ? (int) $association->getEpisodeOffset() : 0;

        $series = new LibraryCheckSeries(
            $key,
            $first->tracker,
            $first->trackerId,
            $first->tracker === null ? $first->provider : null,
            $first->tracker === null ? LibraryRecord::animePage($first->episodeUrl) : null,
            $title,
            $inList,
            $association !== null ? ['folder' => $currentFolder, 'offset' => $currentOffset] : null,
        );

        /** @var array<int, LibraryCheckEntry> $entries */
        $entries = [];
        foreach ($records as $record) {
            if ($record->isRejected() || $record->folder === null || $record->file === null) {
                continue;
            }
            $folder = LibraryScanner::normalizeFolder($record->folder);
            $status = $this->scanner->fileStatus($listing->entries($folder), $record->id, $record->file);
            $entries[$record->id] = new LibraryCheckEntry($record, $status, $listing->hasFolder($folder));
            $series->addEntry($entries[$record->id]);
        }

        $this->markRemoved($entries);
        $this->findMovedFiles($series, $entries, $byScheme);
        $this->checkAssociation($series, $entries, $association, $currentFolder, $currentOffset);
        $this->findDuplicates($entries, $owned);
        $this->findBlockingFiles($series, $entries, $unowned, $association, $currentFolder, $currentOffset);

        return [$series, $entries, $association, $currentFolder];
    }

    /**
     * Downloads marked as removed: their file is gone on purpose. They are reported apart (informative) and never as
     * missing; a file back at its place is said, so that the mark can be cleared.
     *
     * @param array<int, LibraryCheckEntry> $entries
     */
    private function markRemoved(array $entries): void
    {
        foreach ($entries as $entry) {
            $removedAt = $entry->record->removedAt;
            if ($removedAt === null) {
                continue;
            }
            $entry->addIssue(LibraryIssueClass::removed, $entry->fileStatus === LibraryFileStatus::present
                ? sprintf('Marked as removed on %s, but its file is back on disk: unmark it.', $removedAt->format('Y-m-d'))
                : sprintf('Marked as removed on %s: its file is gone on purpose. "Redownload" gets it back.', $removedAt->format('Y-m-d')));
        }
    }

    /**
     * Deduction 1: where the missing files went. Candidates of each missing download, then the (folder, offset) that
     * explains most of them.
     *
     * @param array<int, LibraryCheckEntry> $entries
     * @param array<string, list<array{0: string, 1: string, 2: LibraryEntry, 3: string}>> $byScheme
     */
    private function findMovedFiles(LibraryCheckSeries $series, array $entries, array $byScheme): void
    {
        /** @var array<int, list<LibraryCandidate>> $candidates */
        $candidates = [];
        $unreadable = [];
        foreach ($entries as $id => $entry) {
            if (!$this->isMissingForRelink($entry)) {
                continue;
            }
            $found = $this->candidates($entry->record, $byScheme);
            if ($found === null) {
                $unreadable[$id] = true;
            } elseif ($found !== []) {
                $candidates[$id] = $found;
            }
        }

        // Score of each (folder, offset): the downloads it explains, each with its own file
        $pairs = [];
        foreach ($candidates as $id => $list) {
            foreach ($list as $candidate) {
                $pairs[$candidate->folder . "\0" . $candidate->offset]['names'][$candidate->file][] = $id;
                $pairs[$candidate->folder . "\0" . $candidate->offset]['folder'] = $candidate->folder;
                $pairs[$candidate->folder . "\0" . $candidate->offset]['offset'] = $candidate->offset;
            }
        }
        $scores = [];
        foreach ($pairs as $pairKey => $pair) {
            $explained = [];
            foreach ($pair['names'] as $ids) {
                // Two downloads on one file explain nothing
                if (count($ids) === 1) {
                    $explained[] = $ids[0];
                }
            }
            $scores[$pairKey] = ['folder' => $pair['folder'], 'offset' => $pair['offset'], 'explained' => $explained];
        }
        uasort($scores, static fn(array $a, array $b): int => count($b['explained']) <=> count($a['explained']) ?: strcmp($a['folder'], $b['folder']) ?: $a['offset'] <=> $b['offset']);
        $ranked = array_values($scores);

        $proposal = null;
        $alternatives = [];
        $best = $ranked[0] ?? null;
        if ($best !== null && count($best['explained']) >= 2) {
            $tied = array_values(array_filter($ranked, static fn(array $pair): bool => count($pair['explained']) === count($best['explained'])));
            if (count($tied) === 1) {
                $proposal = $best;
            } else {
                $alternatives = array_map(static fn(array $pair): array => ['folder' => $pair['folder'], 'offset' => $pair['offset'], 'explained' => count($pair['explained'])], $tied);
            }
        }

        // A download explained by the proposal shows only its file; the files the proposal gives to a download are
        // not candidates of the others (an episode really deleted is then "file_missing", not "moved")
        if ($proposal !== null) {
            $assigned = [];
            foreach ($proposal['explained'] as $id) {
                foreach ($candidates[$id] as $candidate) {
                    if ($candidate->folder === $proposal['folder'] && $candidate->offset === $proposal['offset']) {
                        $candidates[$id] = [$candidate->withProposed(true)];
                        $assigned[$candidate->folder . "\0" . $candidate->file] = true;
                        break;
                    }
                }
            }
            foreach ($candidates as $id => $list) {
                if (!in_array($id, $proposal['explained'], true)) {
                    $list = array_values(array_filter($list, static fn(LibraryCandidate $candidate): bool => !isset($assigned[$candidate->folder . "\0" . $candidate->file])));
                    if ($list === []) {
                        unset($candidates[$id]);
                    } else {
                        $candidates[$id] = $list;
                    }
                }
            }
        }

        if ($pairs !== []) {
            $series->relink = [
                'proposal' => $proposal === null ? null : [
                    'folder' => $proposal['folder'],
                    'offset' => $proposal['offset'],
                    'explained' => count($proposal['explained']),
                    // Completed downloads without file, and the others for which a file was found
                    'missing' => count(array_filter($entries, static fn(LibraryCheckEntry $entry): bool => isset($candidates[$entry->record->id])
                        || ($entry->record->state === EpisodeDownloadState::completed && $entry->fileStatus === LibraryFileStatus::missing))),
                ],
                'alternatives' => $alternatives,
            ];
        }

        foreach ($entries as $id => $entry) {
            if (!$this->isMissingForRelink($entry)) {
                if ($entry->record->removedAt === null && $entry->record->state === EpisodeDownloadState::completed && $entry->fileStatus === LibraryFileStatus::partial) {
                    $entry->addIssue(LibraryIssueClass::partial, 'Only pieces of a download are on disk: "Retry" in the download detail resumes it.');
                }
                continue;
            }
            if (isset($candidates[$id])) {
                $entry->setCandidates($candidates[$id]);
                $entry->addIssue(LibraryIssueClass::moved, $entry->record->state === EpisodeDownloadState::completed
                    ? 'The file is not at its place; a file with the same name scheme was found elsewhere (see the candidates).'
                    : 'This download never completed here, but a file for it was found (see the candidates): it was probably downloaded by hand.');
                continue;
            }
            // A download that never completed has no file by definition
            if ($entry->record->state !== EpisodeDownloadState::completed && !$entry->record->hasCompletedAttempt) {
                continue;
            }
            $why = isset($unreadable[$id]) ? ' No other file could be looked for: its provider episode number or file name cannot be read.' : '';
            if ($entry->folderExists) {
                $entry->addIssue(LibraryIssueClass::file_missing, 'The file is not in its folder and no file that can be it was found.' . $why);
            } else {
                $entry->addIssue(LibraryIssueClass::folder_missing, 'The folder of the file does not exist and no file that can be it was found.' . $why);
            }
        }
    }

    /**
     * Deduction 2: whether the present files fit the current season folder, and which one fits them otherwise.
     *
     * @param array<int, LibraryCheckEntry> $entries
     */
    private function checkAssociation(LibraryCheckSeries $series, array $entries, ?SeasonFolder $association, string $currentFolder, int $currentOffset): void
    {
        $present = array_values(array_filter($entries, static fn(LibraryCheckEntry $entry): bool => $entry->record->state === EpisodeDownloadState::completed && $entry->fileStatus === LibraryFileStatus::present));
        if ($present === []) {
            return;
        }

        // 1. The current season folder (the temp folder with offset 0 when there is none)
        $folderOk = true;
        $nameOk = true;
        $episodeOk = true;
        foreach ($present as $entry) {
            $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
            $folderOk = $folderOk && LibraryScanner::normalizeFolder((string) $entry->record->folder) === $currentFolder;
            $nameOk = $nameOk && $expected !== null && $expected['file'] === $entry->record->file;
            $episodeOk = $episodeOk && $expected !== null && $expected['episode'] === $entry->record->episode;
        }

        if ($folderOk && $nameOk) {
            if (!$episodeOk) {
                $this->staleRecords($series, $present, $association, $currentFolder, $currentOffset);
            }
            $this->noteEpisodeNumbers($series, $present, $association, $currentOffset);
            return;
        }

        // 2. The current offset explains every name: only folders differ. 3. Otherwise deduce the offset from the files
        $offset = $nameOk ? $currentOffset : $this->deduceOffset($present);
        if ($offset === null) {
            foreach ($present as $entry) {
                $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
                if (!$this->fits($entry, $expected)) {
                    $entry->setExpected($expected)->addIssue(LibraryIssueClass::misaligned, $association === null
                        ? 'The file is not where a download without season folder goes, and no season folder with one offset explains all the files of the series: check by hand.'
                        : 'The file does not fit the season folder, and no other season folder with one offset explains all the files of the series: check by hand.');
                }
            }
            return;
        }

        // 4. The folder holding most files, among the ones a season folder can use (not the root nor the temp folder)
        $temp = $this->scanner->getTempFolder();
        $byFolder = [];
        foreach ($present as $entry) {
            $folder = LibraryScanner::normalizeFolder((string) $entry->record->folder);
            if ($folder !== '/' && $folder !== $temp && !str_starts_with($folder, $temp . '/')) {
                $byFolder[$folder] = ($byFolder[$folder] ?? 0) + 1;
            }
        }
        if ($byFolder === []) {
            foreach ($present as $entry) {
                $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
                if (!$this->fits($entry, $expected)) {
                    $entry->setExpected($expected)->addIssue(LibraryIssueClass::misaligned, 'The files of the series are in the temp folder or at the library root: no season folder can be proposed, check by hand.');
                }
            }
            return;
        }
        $most = max($byFolder);
        $tied = array_map('strval', array_keys(array_filter($byFolder, static fn(int $count): bool => $count === $most)));
        if (count($tied) > 1 && !in_array($currentFolder, $tied, true)) {
            // As many files in two folders: which one is right cannot be told
            foreach ($present as $entry) {
                $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
                if (!$this->fits($entry, $expected)) {
                    $entry->setExpected($expected)->addIssue(LibraryIssueClass::misaligned, sprintf(
                        'The files of the series are split in equal numbers between %s: no folder can be proposed, check by hand.',
                        implode(' and ', $tied),
                    ));
                }
            }
            return;
        }
        $folder = in_array($currentFolder, $tied, true) ? $currentFolder : $tied[0];

        if ($association !== null && $folder === $currentFolder && $offset === $currentOffset) {
            // The current season folder holds most files and its offset explains the names: the others sit elsewhere.
            // Applying it again would move them into it, which may undo a move made by hand: never proposed
            foreach ($present as $entry) {
                $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
                if (!$this->fits($entry, $expected)) {
                    $entry->setExpected($expected)->addIssue(LibraryIssueClass::misaligned, sprintf(
                        'The file is outside the season folder %s: applying the season folder again would move it there. Check by hand whether it belongs to this series.',
                        $currentFolder,
                    ));
                }
            }
            return;
        }

        $toMove = count(array_filter($present, static fn(LibraryCheckEntry $entry): bool => LibraryScanner::normalizeFolder((string) $entry->record->folder) !== $folder));
        $series->association = [
            'kind' => LibraryIssueClass::association_differs->value,
            'folder' => $folder,
            'offset' => $offset,
            'create' => $association === null,
            'files_to_move' => $toMove,
            'records' => count($present),
        ];
        foreach ($present as $entry) {
            $expected = $this->expected($entry->record, $folder, $offset);
            if (!$this->fits($entry, $expected)) {
                $entry->setExpected($expected)->addIssue(LibraryIssueClass::association_differs, sprintf(
                    'The files of the series fit the season folder %s with offset %d%s.',
                    $folder,
                    $offset,
                    LibraryScanner::normalizeFolder((string) $entry->record->folder) !== $folder ? ': this file would be moved there' : ': only the record changes',
                ));
            }
        }
    }

    /**
     * Folders and names fit the season folder, only the episode numbers of some records are old.
     *
     * @param list<LibraryCheckEntry> $present
     */
    private function staleRecords(LibraryCheckSeries $series, array $present, ?SeasonFolder $association, string $currentFolder, int $currentOffset): void
    {
        if ($association === null) {
            foreach ($present as $entry) {
                $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
                if (!$this->fits($entry, $expected)) {
                    $entry->setExpected($expected)->addIssue(LibraryIssueClass::misaligned, 'The episode number of the record differs from the provider one, and the series has no season folder to apply.');
                }
            }
            return;
        }

        $series->association = [
            'kind' => LibraryIssueClass::records_stale->value,
            'folder' => $currentFolder,
            'offset' => $currentOffset,
            'create' => false,
            'files_to_move' => 0,
            'records' => count($present),
        ];
        foreach ($present as $entry) {
            $expected = $this->expected($entry->record, $currentFolder, $currentOffset);
            if (!$this->fits($entry, $expected)) {
                $entry->setExpected($expected)->addIssue(LibraryIssueClass::records_stale, 'Folder and file name fit the season folder; only the episode number of the record is old: apply the season folder again (no file moves).');
            }
        }
    }

    /**
     * Note for a series whose names fit the season folder offset, while a constant other offset would also give the
     * right episode numbers (a provider that already offsets its file names: provider episode 13 is "Ep_37").
     *
     * @param list<LibraryCheckEntry> $present
     */
    private function noteEpisodeNumbers(LibraryCheckSeries $series, array $present, ?SeasonFolder $association, int $currentOffset): void
    {
        if ($association === null) {
            return;
        }
        $offset = $this->deduceOffset($present);
        if ($offset === null || $offset === $currentOffset) {
            return;
        }
        $series->notes[] = [
            'type' => 'episode_numbers',
            'offset' => $offset,
            'message' => sprintf('The file names are numbered %+d from the provider episode numbers: with offset %d the episode numbers of the records would match the file names, without moving any file.', $offset, $offset),
        ];
    }

    /**
     * The offset that gives exactly the current name of every present file, deduced from the first readable one.
     *
     * @param list<LibraryCheckEntry> $present
     */
    private function deduceOffset(array $present): ?int
    {
        $offset = null;
        foreach ($present as $entry) {
            $offset = $this->offsetOf($entry->record, (string) $entry->record->file);
            if ($offset !== null) {
                break;
            }
        }
        if ($offset === null) {
            return null;
        }
        foreach ($present as $entry) {
            $expected = $this->expected($entry->record, '/', $offset);
            if ($expected === null || $expected['file'] !== $entry->record->file) {
                return null;
            }
        }

        return $offset;
    }

    /**
     * Two downloads on the same file.
     *
     * @param array<int, LibraryCheckEntry> $entries
     * @param array<string, array<string, list<int>>> $owned
     */
    private function findDuplicates(array $entries, array $owned): void
    {
        foreach ($entries as $id => $entry) {
            $ids = $owned[LibraryScanner::normalizeFolder((string) $entry->record->folder)][(string) $entry->record->file] ?? [];
            if (count($ids) > 1) {
                $others = array_values(array_diff($ids, [$id]));
                $entry->setDuplicateOf($others)->addIssue(LibraryIssueClass::duplicate, sprintf(
                    'Download%s #%s point%s to the same file: keep only one.',
                    count($others) > 1 ? 's' : '',
                    implode(', #', $others),
                    count($others) > 1 ? '' : 's',
                ));
            }
        }
    }

    /**
     * A file with no record at the name the reorganization would compute for a download that cannot take it: the
     * season folder drawer would refuse with "already exists on disk".
     *
     * @param array<int, LibraryCheckEntry> $entries
     * @param array<string, array<string, LibraryEntry>> $unowned
     */
    private function findBlockingFiles(LibraryCheckSeries $series, array $entries, array $unowned, ?SeasonFolder $association, string $currentFolder, int $currentOffset): void
    {
        // [which, folder, offset, only for the downloads whose file is looked for elsewhere]
        $options = [];
        if ($association !== null) {
            $options[] = ['current', $currentFolder, $currentOffset, false];
        }
        if ($series->association !== null && $series->association['kind'] === LibraryIssueClass::association_differs->value) {
            $options[] = ['proposed', $series->association['folder'], $series->association['offset'], false];
        }
        if (($series->relink['proposal'] ?? null) !== null) {
            // The relink proposal is about the missing files only
            $options[] = ['proposed', $series->relink['proposal']['folder'], $series->relink['proposal']['offset'], true];
        }

        foreach ($entries as $entry) {
            if ($entry->record->state->isRejected()) {
                continue;
            }
            $ownCandidates = [];
            foreach ($entry->getCandidates() as $candidate) {
                $ownCandidates[$candidate->folder . "\0" . $candidate->file] = true;
            }
            foreach ($options as [$which, $folder, $offset, $missingOnly]) {
                if ($missingOnly && !$this->isMissingForRelink($entry)) {
                    continue;
                }
                $expected = $this->expected($entry->record, $folder, $offset);
                if ($expected === null || $expected['file'] === null) {
                    continue;
                }
                $isCurrent = LibraryScanner::normalizeFolder((string) $entry->record->folder) === $folder && $entry->record->file === $expected['file'];
                if ($isCurrent || !isset($unowned[$folder][$expected['file']]) || isset($ownCandidates[$folder . "\0" . $expected['file']])) {
                    continue;
                }
                $entry->setBlocking(['folder' => $folder, 'file' => $expected['file'], 'association' => $which])
                    ->addIssue(LibraryIssueClass::blocking_file, sprintf(
                        'A file with no record is at %s/%s, the name the %s season folder gives this download: the season folder drawer will refuse with "already exists on disk" until it is renamed, moved or deleted by hand.',
                        $folder, $expected['file'], $which,
                    ));
                break;
            }
        }
    }

    /**
     * Video files with no record in the season folder, other than the candidates found for any series.
     *
     * @param array<string, array<string, LibraryEntry>> $unowned
     * @param array<string, true> $candidates "folder\0file" of every candidate of the report
     */
    private function noteUnownedFiles(LibraryCheckSeries $series, array $unowned, array $candidates, ?SeasonFolder $association, string $currentFolder): void
    {
        if ($association === null || !isset($unowned[$currentFolder])) {
            return;
        }
        $names = array_values(array_filter(array_map('strval', array_keys($unowned[$currentFolder])), static fn(string $name): bool => !isset($candidates[$currentFolder . "\0" . $name])));
        if ($names === []) {
            return;
        }
        natcasesort($names);
        $series->notes[] = [
            'type' => 'unowned_files',
            'folder' => $currentFolder,
            'count' => count($names),
            'names' => array_slice(array_values($names), 0, self::MAX_NOTE_NAMES),
        ];
    }

    /**
     * Files with no record whose name is exactly the one the download's provider originals give with some offset.
     *
     * @param array<string, list<array{0: string, 1: string, 2: LibraryEntry, 3: string}>> $byScheme
     * @return list<LibraryCandidate>|null null when the originals cannot be read
     */
    private function candidates(LibraryRecord $record, array $byScheme): ?array
    {
        $parsed = $this->calculator->parseFileName($record->originalFile);
        $pages = $this->calculator->parseEpisodes($record->originalEpisode);
        if ($parsed === null || $pages === []) {
            return null;
        }

        $found = [];
        foreach ($byScheme[$parsed->scheme()] ?? [] as [$folder, $name, $entry, $number]) {
            $offset = $this->offsetBetween($pages[0], $number);
            if ($offset === null) {
                continue;
            }
            $expected = $this->expected($record, $folder, $offset);
            if ($expected !== null && $expected['file'] === $name) {
                $found[] = new LibraryCandidate($folder, $name, $offset, $entry->size, $entry->mtime);
            }
        }

        return $found;
    }

    /**
     * The offset that turns the provider episode number of $record into the number of its file name $file.
     */
    private function offsetOf(LibraryRecord $record, string $file): ?int
    {
        $parsed = $this->calculator->parseFileName($file);
        $pages = $this->calculator->parseEpisodes($record->originalEpisode);

        return $parsed === null || $pages === [] ? null : $this->offsetBetween($pages[0], $parsed->number);
    }

    /**
     * Integer offset from the first provider episode number to the first number of a file name token, null when there is none.
     */
    private function offsetBetween(int|float $page, string $fileNumber): ?int
    {
        $numbers = $this->calculator->parseEpisodes($fileNumber);
        if ($numbers === []) {
            return null;
        }
        $difference = $numbers[0] - $page;
        if (floor($difference) != $difference || abs($difference) > self::MAX_OFFSET) {
            return null;
        }

        return (int) $difference;
    }

    /**
     * What the reorganization gives the download with a season folder: the same rule as its preview (a download
     * without original file keeps its name).
     *
     * @return array{folder: string, file: ?string, episode: string}|null null when the offset makes an episode negative
     */
    private function expected(LibraryRecord $record, string $folder, int $offset): ?array
    {
        try {
            $numbering = $this->calculator->compute($record->originalEpisode, $record->originalFile, $offset);
        } catch (InvalidEpisodeNumberException) {
            return null;
        }

        return [
            'folder' => $folder,
            'file' => $record->originalFile === null ? $record->file : $numbering->getFile(),
            'episode' => $numbering->getEpisode(),
        ];
    }

    /**
     * @param array{folder: string, file: ?string, episode: string}|null $expected
     */
    private function fits(LibraryCheckEntry $entry, ?array $expected): bool
    {
        return $expected !== null
            && LibraryScanner::normalizeFolder((string) $entry->record->folder) === $expected['folder']
            && $entry->record->file === $expected['file']
            && $entry->record->episode === $expected['episode'];
    }

    /**
     * A download whose file is looked for elsewhere: a completed one without file, or one that never completed here
     * (queued or failed, possibly with pieces of its download left) whose file may have been placed by hand. Never a
     * download marked as removed: its file is gone on purpose.
     */
    private function isMissingForRelink(LibraryCheckEntry $entry): bool
    {
        if ($entry->record->removedAt !== null) {
            return false;
        }

        return match ($entry->record->state) {
            EpisodeDownloadState::completed => $entry->fileStatus === LibraryFileStatus::missing,
            EpisodeDownloadState::created, EpisodeDownloadState::error_starting, EpisodeDownloadState::error_downloading => $entry->fileStatus !== LibraryFileStatus::present,
            default => false,
        };
    }

    /**
     * @param array<string, LibraryEntry> $entries the names of $folder
     * @param array<string, array<string, list<int>>> $owned
     */
    private function isUnownedVideo(string $folder, string $name, LibraryEntry $entry, array $entries, array $owned): bool
    {
        return !$entry->link
            && LibraryScanner::isVideoName($name)
            && !isset($entries[$name . '.part'])
            && !isset($owned[$folder][$name]);
    }

    private function elapsed(int $start): int
    {
        return intdiv(hrtime(true) - $start, 1_000_000);
    }
}
