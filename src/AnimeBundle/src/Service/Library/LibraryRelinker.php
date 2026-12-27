<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\EpisodeDownloadAttempt;
use App\AnimeBundle\Exception\AnimeLibraryBusyException;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\LibraryFixConflictException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Library\LibraryEntry;
use App\AnimeBundle\Model\Library\LibraryFileStatus;
use App\AnimeBundle\Model\Library\LibraryFixIssue;
use App\AnimeBundle\Model\Library\RelinkPlan;
use App\AnimeBundle\Model\Library\RelinkPlanRow;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use App\AnimeBundle\Service\Reorganization\LibraryFiles;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Relink: point download records to files found on disk (files moved or renamed by hand, an episode downloaded by
 * hand after the site failed). Only the folder and the file name of a record change; a download that never completed
 * here also becomes completed, with an attempt by the worker "relink", and the leftover pieces of its old download are
 * deleted. No file is ever moved or renamed, and the season folder, the episode numbers and the originals stay.
 *
 * Preview first, always: execution computes the preview again holding the library guard and applies it only when its
 * fingerprint is the one the user saw. See the "Library check" section of the bundle README.
 */
class LibraryRelinker
{
    /** Worker of the attempt that marks a download relinked to a file placed by hand */
    public const string WORKER = 'relink';
    /** The largest offset the season folder drawer accepts */
    private const int MAX_OFFSET = 10000;

    public function __construct(
        private readonly EpisodeDownloadRepository       $downloadRepository,
        private readonly SeasonFolderOperationRepository $operationRepository,
        private readonly LibraryScanner                  $scanner,
        private readonly LibraryFiles                    $files,
        private readonly EpisodeNumberCalculator         $calculator,
        private readonly AnimeLibraryGuard               $guard,
        private readonly AnimeLibraryChecker             $checker,
        private readonly EntityManagerInterface          $entityManager,
        #[Target('anime.library')]
        private readonly LoggerInterface                 $auditLogger,
    ) {
    }

    /**
     * @param list<array{download_id: int, library?: string, folder: string, file: string}> $rows the chosen file of
     *        each download, in its library ("series" when missing)
     */
    public function preview(array $rows): RelinkPlan
    {
        /** @var array<string, array<string, LibraryEntry>|null> $listings */
        $listings = [];
        $planRows = [];
        $targets = [];
        // The series library always, and every library a row reads
        $libraries = [Library::series];
        foreach ($rows as $input) {
            $row = $this->row($input, $listings);
            $planRows[] = $row;
            $libraries[] = $row->targetLibrary;
            if ($row->download !== null) {
                $libraries[] = $row->download->getLibrary();
                $targets[$row->targetLibrary->value . "\0" . $row->targetFolder . "\0" . $row->targetFile][] = $row;
            }
        }

        $errors = [];
        $reason = $this->scanner->firstUnreachableReason($libraries);
        if ($reason !== null) {
            $errors[] = new LibraryFixIssue('library_unreachable', $reason);
        }
        $pending = $this->operationRepository->findPending();
        if ($pending !== null) {
            $errors[] = new LibraryFixIssue('operation_pending', sprintf('Season folder operation #%d was interrupted: run its recovery from the Season Folders page first.', $pending->getId()));
        }
        if ($rows === []) {
            $errors[] = new LibraryFixIssue('no_rows', 'Choose at least one download.');
        }
        $ids = array_count_values(array_map(static fn(RelinkPlanRow $row): int => $row->downloadId, $planRows));
        foreach ($planRows as $row) {
            if ($ids[$row->downloadId] > 1) {
                $row->errors[] = new LibraryFixIssue('duplicate_download', sprintf('Download #%d is chosen in %d rows: keep only one.', $row->downloadId, $ids[$row->downloadId]));
            }
        }
        foreach ($targets as $sameTarget) {
            if (count($sameTarget) > 1) {
                foreach ($sameTarget as $row) {
                    $row->errors[] = new LibraryFixIssue('same_target', sprintf('%d downloads would point to %s: keep only one.', count($sameTarget), $row->targetLibrary->display($row->targetFolder, $row->targetFile)));
                }
            }
        }

        $warnings = [];
        $pairs = [];
        foreach ($planRows as $row) {
            if ($row->download !== null) {
                $pairs[$row->targetLibrary->value . "\0" . $row->targetFolder . "\0" . ($row->offset ?? 'manual')] = true;
            }
        }
        if (count($pairs) > 1) {
            $warnings[] = new LibraryFixIssue('mixed_offsets', 'The chosen downloads do not share one folder and offset: a season folder has one offset, so applying one later would rename some of these files (its preview shows which).');
        }

        return new RelinkPlan($planRows, $errors, $warnings, $this->fingerprint($planRows, $errors));
    }

    /**
     * Apply a previewed Relink, holding the library guard.
     *
     * @param list<array{download_id: int, library?: string, folder: string, file: string}> $rows
     * @return array{applied: list<array{download_id: int, library: string, folder: string, file: string, state: string}>, warnings: list<string>, next: list<array<string, mixed>>}
     * @throws LibraryFixConflictException when the preview changed or has errors (with the new preview)
     * @throws AnimeLibraryBusyException when the guard stays busy, or a season folder operation waits for its recovery
     */
    public function execute(array $rows, string $fingerprint): array
    {
        [$applied, $warnings, $series] = $this->guard->runOrFail(function () use ($rows, $fingerprint): array {
            $plan = $this->preview($rows);
            if (!$plan->canApply()) {
                throw new LibraryFixConflictException('The relink cannot be applied: see the problems in the preview.', $plan->toArray());
            }
            if ($plan->fingerprint !== $fingerprint) {
                throw new LibraryFixConflictException('The files or the downloads changed since the preview: check the new preview.', $plan->toArray());
            }

            $now = new \DateTime();
            $applied = [];
            $series = [];
            $log = [];
            foreach ($plan->rows as $row) {
                $download = $row->download;
                \assert($download instanceof EpisodeDownload);
                $before = sprintf('%s (%s)', $download->getLibrary()->display($download->getFolder(), $download->getFile()), $download->getState()?->value);
                $download->setLibrary($row->targetLibrary)->setFolder($row->targetFolder)->setFile($row->targetFile)->setRemovedAt(null);
                if ($row->becomesCompleted()) {
                    $download->setState(EpisodeDownloadState::completed)->setCompleted($now);
                    $download->addAttempt(new EpisodeDownloadAttempt()
                        ->setState(EpisodeDownloadState::completed)
                        ->setStarted($now)
                        ->setCompleted($now)
                        ->setWorker(self::WORKER));
                }
                $applied[] = ['download_id' => $row->downloadId, 'library' => $row->targetLibrary->value, 'folder' => $row->targetFolder, 'file' => $row->targetFile, 'state' => EpisodeDownloadState::completed->value];
                $log[] = [$row->downloadId, $before, sprintf('%s (completed)', $row->targetLibrary->display($row->targetFolder, $row->targetFile)), $row->offset];
                $trigger = $download->getTriggerTracker();
                if ($trigger !== null) {
                    $series[$trigger->getTracker() . ':' . $trigger->getTrackerId()] = [$trigger->getTracker(), $trigger->getTrackerId()];
                }
            }
            // One flush: Doctrine writes every record in one transaction
            $this->entityManager->flush();
            foreach ($log as [$id, $before, $after, $offset]) {
                $this->auditLogger->notice('Relink download #{id}: {before} -> {after} ({how})', [
                    'id' => $id, 'before' => $before, 'after' => $after, 'how' => $offset === null ? 'manual pick' : 'offset ' . $offset,
                ]);
            }

            // The leftover pieces of the downloads that never completed here, once the records point to their file
            $warnings = [];
            foreach ($plan->rows as $row) {
                foreach ($row->pieces as $piece) {
                    $path = $piece['library']->display($piece['folder'], $piece['file']);
                    try {
                        $this->files->unlink($piece['library'], $piece['folder'], $piece['file']);
                        $this->auditLogger->notice('Relink download #{id}: deleted the leftover piece {path} ({size} bytes)', [
                            'id' => $row->downloadId, 'path' => $path, 'size' => $piece['size'],
                        ]);
                    } catch (\Throwable $e) {
                        $warnings[] = sprintf('%s could not be deleted: %s', $path, $e->getMessage());
                        $this->auditLogger->warning('Relink download #{id}: the leftover piece {path} could not be deleted: {error}', [
                            'id' => $row->downloadId, 'path' => $path, 'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            return [$applied, $warnings, $series];
        });

        // The season folder that now fits each relinked series: a fresh, read-only check outside the guard
        $next = [];
        foreach ($series as $key => [$tracker, $trackerId]) {
            try {
                $checked = $this->checker->check($tracker, $trackerId)->series[0] ?? null;
            } catch (\Throwable $e) {
                // The relink is done: a failing check only loses the proposal (the page can run the check again)
                $this->auditLogger->warning('Relink: the check of {key} after the relink failed: {error}', ['key' => $key, 'error' => $e->getMessage()]);
                $checked = null;
            }
            $next[] = [
                'series_key' => $key,
                'tracker' => $tracker,
                'tracker_id' => $trackerId,
                'title' => $checked?->title,
                'association' => $checked?->association,
            ];
        }

        return ['applied' => $applied, 'warnings' => $warnings, 'next' => $next];
    }

    /**
     * Video files of a folder of $library that no download record uses, for a manual pick.
     *
     * @return array{library: string, folder: string, exists: bool, files: list<array{file: string, size: int, mtime: string}>}
     */
    public function unownedFiles(Library $library, string $folder): array
    {
        $folder = LibraryScanner::normalizeFolder($folder);
        $entries = $this->isHidden($folder) || !$this->scanner->isInsideLibrary($library, $folder) ? null : $this->scanner->listFolder($library, $folder);
        if ($entries === null) {
            return ['library' => $library->value, 'folder' => $folder, 'exists' => false, 'files' => []];
        }

        // Byte for byte: the database collation ignores case, the filesystem does not
        $owned = [];
        foreach ($this->downloadRepository->findBy(['library' => $library, 'folder' => $folder]) as $download) {
            if ($download->getFolder() === $folder && $download->getFile() !== null && !$download->getState()?->isRejected()) {
                $owned[$download->getFile()] = true;
            }
        }

        $files = [];
        foreach ($entries as $name => $entry) {
            $name = (string) $name;
            if (!$entry->link && LibraryScanner::isVideoName($name) && !isset($entries[$name . '.part']) && !isset($owned[$name])) {
                $files[] = ['file' => $name, 'size' => $entry->size, 'mtime' => $this->formatTime($entry->mtime)];
            }
        }
        usort($files, static fn(array $a, array $b): int => strnatcasecmp($a['file'], $b['file']));

        return ['library' => $library->value, 'folder' => $folder, 'exists' => true, 'files' => $files];
    }

    /**
     * @param array{download_id: int, library?: string, folder: string, file: string} $input
     * @param array<string, array<string, LibraryEntry>|null> $listings folders already read
     */
    private function row(array $input, array &$listings): RelinkPlanRow
    {
        $targetLibrary = Library::tryFrom((string) ($input['library'] ?? Library::series->value)) ?? Library::series;
        $targetFolder = LibraryScanner::normalizeFolder((string) $input['folder']);
        $targetFile = (string) $input['file'];
        $download = $this->downloadRepository->find((int) $input['download_id']);
        $row = new RelinkPlanRow((int) $input['download_id'], $download, $targetLibrary, $targetFolder, $targetFile);
        if ($download === null) {
            $row->errors[] = new LibraryFixIssue('download_not_found', 'This download does not exist any more.');
            return $row;
        }

        $state = $download->getState();
        $eligible = in_array($state, [EpisodeDownloadState::completed, EpisodeDownloadState::created, EpisodeDownloadState::cancelled], true) || $state?->isError();
        if (!$eligible) {
            $row->errors[] = new LibraryFixIssue('state', $state === EpisodeDownloadState::downloading
                ? 'It is being downloaded, or its download was interrupted: use "Retry" in the download detail.'
                : 'A refused download cannot be relinked.');
        }

        // Where it points now
        $currentLibrary = $download->getLibrary();
        $currentFolder = $download->getFolder() !== null ? LibraryScanner::normalizeFolder($download->getFolder()) : null;
        $row->fileStatus = $currentFolder !== null && $download->getFile() !== null
            ? $this->scanner->fileStatus($this->listing($listings, $currentLibrary, $currentFolder), (int) $download->getId(), $download->getFile())
            : LibraryFileStatus::missing;
        if ($eligible && $row->fileStatus === LibraryFileStatus::present) {
            $row->errors[] = new LibraryFixIssue('not_missing', 'Its file is at its place: nothing to relink.');
        } elseif ($eligible && $state === EpisodeDownloadState::completed && $row->fileStatus === LibraryFileStatus::partial) {
            $row->errors[] = new LibraryFixIssue('not_missing', 'Only pieces of its download are at its place: "Retry" in the download detail resumes it.');
        }

        // The chosen file
        $this->checkTarget($row, $download, $listings);

        // Why it fits
        $row->offset = $this->offsetOf($download, $targetFile);
        if ($row->offset === null) {
            $row->warnings[] = new LibraryFixIssue('manual', 'This name is not the one the provider originals give with any offset: a season folder applied later may rename it (its preview will show it).');
        }
        if ($eligible && $row->becomesCompleted()) {
            $row->warnings[] = new LibraryFixIssue('becomes_completed', sprintf('This download is "%s": it becomes completed, with an attempt by "%s".', $state?->value, self::WORKER));
        }

        // The leftover pieces of a download that never completed here. When another record points to the same file,
        // the pieces named after the file (".part", ".ytdl", fragments) may be its own: only the ones named after this
        // download's id (a redownload's temporary file) are deleted
        if ($eligible && $state !== EpisodeDownloadState::completed && $currentFolder !== null && $download->getFile() !== null) {
            $redownload = EpisodeDownloadManager::redownloadNameOf((int) $download->getId(), $download->getFile());
            $sharing = array_values(array_filter(
                $this->downloadRepository->findByFolderAndFile($currentLibrary, $currentFolder, $download->getFile()),
                static fn(EpisodeDownload $other): bool => $other->getId() !== $download->getId() && !$other->getState()?->isRejected(),
            ));
            if ($sharing === []) {
                $names = EpisodeDownloadManager::partialNamesOf((int) $download->getId(), $download->getFile());
                $prefixes = [$download->getFile() . '.part-Frag', $redownload . '.part-Frag'];
            } else {
                $names = [$redownload, $redownload . '.part', $redownload . '.ytdl'];
                $prefixes = [$redownload . '.part-Frag'];
                $row->warnings[] = new LibraryFixIssue('shared_pieces', sprintf(
                    'Download #%d points to the same file: the pieces named after it (.part, .ytdl) are kept, since they may be that download\'s.',
                    $sharing[0]->getId(),
                ));
            }
            foreach ($this->listing($listings, $currentLibrary, $currentFolder) ?? [] as $name => $entry) {
                $name = (string) $name;
                $isPiece = in_array($name, $names, true) || array_filter($prefixes, static fn(string $prefix): bool => str_starts_with($name, $prefix)) !== [];
                if ($isPiece && !$entry->link) {
                    $row->pieces[] = ['library' => $currentLibrary, 'folder' => $currentFolder, 'file' => $name, 'size' => $entry->size, 'mtime' => $entry->mtime];
                }
            }
        }

        return $row;
    }

    /**
     * The chosen file must be a regular file of the library, not hidden nor a link, and no other record may use it.
     *
     * @param array<string, array<string, LibraryEntry>|null> $listings
     */
    private function checkTarget(RelinkPlanRow $row, EpisodeDownload $download, array &$listings): void
    {
        $name = $row->targetFile;
        $library = $row->targetLibrary;
        $path = $library->display($row->targetFolder, $name);
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, "\0") || str_starts_with($name, '.') || $this->isHidden($row->targetFolder)) {
            $row->errors[] = new LibraryFixIssue('target_invalid', sprintf('%s is not a file the library check can use (hidden, or not a file name).', $path));
            return;
        }
        // The columns hold 255 characters
        if (strlen($row->targetFolder) > 255 || strlen($name) > 255) {
            $row->errors[] = new LibraryFixIssue('target_invalid', 'The folder or the file name is longer than 255 characters.');
            return;
        }
        if (!LibraryScanner::isVideoName($name)) {
            $row->errors[] = new LibraryFixIssue('target_invalid', sprintf('%s is not a video file (%s).', $name, implode(', ', LibraryScanner::VIDEO_EXTENSIONS)));
            return;
        }
        $entries = $this->scanner->isInsideLibrary($library, $row->targetFolder) ? $this->listing($listings, $library, $row->targetFolder) : null;
        $entry = $entries[$name] ?? null;
        if ($entry === null) {
            $row->errors[] = new LibraryFixIssue('target_missing', sprintf('%s does not exist in the library.', $path));
            return;
        }
        if ($entry->link) {
            $row->errors[] = new LibraryFixIssue('target_invalid', sprintf('%s is a symbolic link.', $path));
            return;
        }
        if (isset($entries[$name . '.part'])) {
            $row->errors[] = new LibraryFixIssue('target_invalid', sprintf('%s is still being downloaded (a .part is next to it).', $path));
            return;
        }
        $row->target = $this->files->stat($library, $row->targetFolder, $name);
        foreach ($this->downloadRepository->findByFolderAndFile($library, $row->targetFolder, $name) as $owner) {
            if ($owner->getId() !== $download->getId() && !$owner->getState()?->isRejected()) {
                $row->errors[] = new LibraryFixIssue('target_owned', sprintf('%s is the file of download #%d.', $name, $owner->getId()));
            }
        }
    }

    /**
     * The integer offset whose name, computed from the download's provider originals, is exactly $file; null if none.
     * The name of its part in a film in parts ("<name>_part<N>", N its position among the parts) is offset 0 too.
     */
    private function offsetOf(EpisodeDownload $download, string $file): ?int
    {
        // Moved without renaming: offset 0 keeps the provider name byte for byte (also names without a number)
        if ($download->getOriginalFile() === $file) {
            return 0;
        }
        if (str_contains($file, '_part') && $this->partNameOf($download) === $file) {
            return 0;
        }
        $pages = $this->calculator->parseEpisodes($download->getOriginalEpisode());
        $parsed = $this->calculator->parseFileName($file);
        $numbers = $parsed !== null ? $this->calculator->parseEpisodes($parsed->number) : [];
        if ($pages === [] || $numbers === [] || $download->getOriginalFile() === null) {
            return null;
        }
        $difference = $numbers[0] - $pages[0];
        if (floor($difference) != $difference || abs($difference) > self::MAX_OFFSET) {
            return null;
        }
        try {
            $computed = $this->calculator->compute($download->getOriginalEpisode(), $download->getOriginalFile(), (int) $difference)->getFile();
        } catch (InvalidEpisodeNumberException) {
            return null;
        }

        return $computed === $file ? (int) $difference : null;
    }

    /**
     * The name the download would have as a part of a film in parts: N is its position among the accepted downloads of
     * its series not marked as removed (EpisodeNumberCalculator::partNumbers()); null when it cannot be numbered.
     */
    private function partNameOf(EpisodeDownload $download): ?string
    {
        $trigger = $download->getTriggerTracker();
        if ($trigger === null) {
            return null;
        }
        $episodes = [];
        foreach ($this->downloadRepository->findSeriesDownloads($trigger->getTracker(), $trigger->getTrackerId()) as $other) {
            if (!$other->getState()?->isRejected() && ($other->getRemovedAt() === null || $other === $download)) {
                $episodes[(int) $other->getId()] = $other->getOriginalEpisode();
            }
        }
        $part = $this->calculator->partNumbers($episodes)[(int) $download->getId()] ?? null;

        return $part === null ? null : $this->calculator->partFileName($download->getOriginalFile(), $part);
    }

    /**
     * @param list<RelinkPlanRow> $rows
     * @param list<LibraryFixIssue> $errors
     */
    private function fingerprint(array $rows, array $errors): string
    {
        $data = [
            array_map(static fn(LibraryFixIssue $issue): string => $issue->code, $errors),
            array_map(static fn(RelinkPlanRow $row): array => [
                $row->downloadId,
                $row->download?->getState()?->value,
                $row->download?->getLibrary()->value,
                $row->download?->getFolder(),
                $row->download?->getFile(),
                $row->download?->getRemovedAt()?->format(\DATE_ATOM),
                $row->fileStatus?->value,
                $row->targetLibrary->value,
                $row->targetFolder,
                $row->targetFile,
                $row->target,
                $row->offset,
                array_map(static fn(array $piece): array => [$piece['file'], $piece['size'], $piece['mtime']], $row->pieces),
                array_map(static fn(LibraryFixIssue $issue): string => $issue->code, [...$row->errors, ...$row->warnings]),
            ], $rows),
        ];

        return hash('sha256', serialize($data));
    }

    /**
     * @param array<string, array<string, LibraryEntry>|null> $listings
     * @return array<string, LibraryEntry>|null
     */
    private function listing(array &$listings, Library $library, string $folder): ?array
    {
        $key = $library->value . "\0" . $folder;
        if (!array_key_exists($key, $listings)) {
            $listings[$key] = $this->scanner->listFolder($library, $folder);
        }

        return $listings[$key];
    }

    /**
     * A folder the library walk skips (a name starting with a dot somewhere in the path).
     */
    private function isHidden(string $folder): bool
    {
        return str_contains($folder, '/.');
    }

    private function formatTime(int $timestamp): string
    {
        return new \DateTimeImmutable('@' . $timestamp)->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DATE_ATOM);
    }
}
