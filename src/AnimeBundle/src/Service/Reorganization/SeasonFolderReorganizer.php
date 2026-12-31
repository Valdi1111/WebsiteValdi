<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\InvalidEpisodeNumberException;
use App\AnimeBundle\Exception\ReorganizationConflictException;
use App\AnimeBundle\Exception\ReorganizationFailedException;
use App\AnimeBundle\Exception\ReorganizationFileException;
use App\AnimeBundle\Model\EpisodeDownloadState;
use App\AnimeBundle\Model\EpisodeNumberingWarning;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationAction;
use App\AnimeBundle\Model\Reorganization\ReorganizationFile;
use App\AnimeBundle\Model\Reorganization\ReorganizationIssue;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\ReorganizationPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationRequest;
use App\AnimeBundle\Model\Reorganization\ReorganizationRow;
use App\AnimeBundle\Model\Reorganization\ReorganizationUnownedFile;
use App\AnimeBundle\Model\Reorganization\SeasonFolderOperationState;
use App\AnimeBundle\Model\Reorganization\TakenEpisodes;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Service\EpisodeNumberCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Filesystem\Path;

/**
 * Creates, edits and deletes season folders, moving and renumbering the files of the series
 * (see the bundle README, "Season folders").
 *
 * The same planner builds the preview and the execution: execute() recomputes the plan holding the library guard,
 * and runs it only when its fingerprint equals the previewed one and it has no blocking error.
 *
 * Execution, holding the guard:
 * 1. the journal (anime_season_folder_operation) is written with every file to move, its temporary name and its inode, and
 *    the folders the operation creates (with the .plexmatch it creates in them);
 * 2. the missing folders are created, one by one from the top; then every file goes to a unique temporary name in its
 *    target folder (".reorg-<token>-<n>");
 * 3. every temporary name becomes the target name with link() + unlink(): link() never overwrites; then the disk
 *    journal is committed (fsync), so the records never point to names a power loss could undo;
 * 4. records, association and journal state ("db_saved") are saved in one transaction;
 * 5. the journal is closed ("done").
 * A file error in 2–3 undoes the moves at once, and removes the folders it created (when empty). If the process dies, or the database fails, the operation stays
 * pending and blocks the library until SeasonFolderRecovery runs.
 *
 * An edit also takes along the video files without record of the folder it leaves (SeasonFolderUnownedFiles): the ones
 * of the anime, or the ones the user chose. They are moved and renamed like the others, and no record is made for them.
 *
 * Two libraries (Library): the target folder is in the library of the request (the films library has no .plexmatch and
 * offset 0), the files come from the library of each record. A file moves between them only when they are on one
 * filesystem (link() + unlink(), never a copy): otherwise the preview refuses with cross_device.
 *
 * Not a readonly class: services using locks may become lazy.
 */
class SeasonFolderReorganizer
{
    /** Temporary names of the files being moved */
    public const string TEMP_PREFIX = '.reorg-';

    public function __construct(
        private readonly SeasonFolderOperationRepository $operationRepository,
        private readonly SeasonFolderRepository    $seasonFolderRepository,
        private readonly EpisodeDownloadRepository $downloadRepository,
        private readonly EpisodeNumberCalculator   $calculator,
        private readonly EpisodeDownloadManager    $downloadManager,
        private readonly LibraryFiles              $files,
        private readonly LibraryScanner            $scanner,
        private readonly LibraryRoots              $roots,
        private readonly FolderEpisodeNumbers      $folderNumbers,
        private readonly SeasonFolderUnownedFiles  $unownedFiles,
        private readonly AnimeLibraryGuard         $guard,
        private readonly SeasonFolderRecovery      $recovery,
        private readonly EntityManagerInterface    $entityManager,
        #[Autowire(param: 'anime.temp_folder')]
        private readonly string                    $tempFolder,
        #[Target('anime.library')]
        private readonly LoggerInterface           $auditLogger,
    ) {
    }

    /**
     * The operation left half done, if any.
     */
    public function pendingOperation(): ?SeasonFolderOperation
    {
        return $this->operationRepository->findPending();
    }

    /**
     * Run the recovery of the operation left half done, if any.
     *
     * @param bool $wait wait for the guard as long as needed (console); false for web requests
     * @return array{0: SeasonFolderOperation, 1: list<string>}|null the operation and the problems left
     */
    public function recoverPending(bool $wait = false): ?array
    {
        $recover = function (): ?array {
            $pending = $this->operationRepository->findPending();

            return $pending === null ? null : [$pending, $this->recovery->recover($pending)];
        };

        return $wait ? $this->guard->run($recover, checkPending: false) : $this->guard->runOrFail($recover, checkPending: false);
    }

    /**
     * Give up the operation left half done, if any, when the recovery cannot solve its problems.
     */
    public function abandonPending(string $reason): ?SeasonFolderOperation
    {
        return $this->guard->run(function () use ($reason): ?SeasonFolderOperation {
            $pending = $this->operationRepository->findPending();
            if ($pending !== null) {
                $this->recovery->abandon($pending, $reason);
            }

            return $pending;
        }, checkPending: false);
    }

    /**
     * Preview (web requests: waits at most a few seconds for the guard).
     */
    public function preview(ReorganizationRequest $request): ReorganizationPlan
    {
        return $this->guard->runOrFail(fn(): ReorganizationPlan => $this->plan($request));
    }

    /**
     * Execute the operation previewed with $fingerprint.
     *
     * @throws ReorganizationConflictException when the preview changed or has blocking errors (nothing was touched)
     * @throws ReorganizationFailedException when a file could not be moved (undone) or the database failed (pending)
     */
    public function execute(ReorganizationRequest $request, string $fingerprint): ReorganizationPlan
    {
        return $this->guard->runOrFail(function () use ($request, $fingerprint): ReorganizationPlan {
            $plan = $this->plan($request);
            if (!hash_equals($plan->getFingerprint(), $fingerprint)) {
                throw new ReorganizationConflictException('The library changed since the preview: check the new preview and apply again.', $plan);
            }
            if ($plan->hasErrors()) {
                throw new ReorganizationConflictException('The operation has blocking errors: ' . implode(' ', $plan->errorMessages()), $plan);
            }

            $operation = $this->prepare($plan);

            try {
                $this->createFolders($operation);
                $this->moveFiles($operation);
                $this->writePlexmatch($plan->getPlexmatch(), $operation);
                $this->syncFiles($operation, $plan->getPlexmatch());
            } catch (ReorganizationFileException $e) {
                $operation->setError($e->getMessage());
                $problems = $this->recovery->recover($operation);
                $this->auditLogger->error('Season folder operation #{id} failed: {error}', ['id' => $operation->getId(), 'error' => $e->getMessage(), 'problems' => $problems]);
                throw new ReorganizationFailedException($problems === []
                    ? 'A folder could not be created or a file could not be moved, so the operation was undone: ' . $e->getMessage()
                    : 'A folder could not be created or a file could not be moved, and the operation could not be fully undone: ' . implode(' ', $problems));
            }

            try {
                $this->saveRecords($plan, $operation);
            } catch (\Throwable $e) {
                // The commit may or may not have happened: the recovery reads the journal state and decides
                $this->auditLogger->error('Season folder operation #{id}: saving the records failed: {error}', ['id' => $operation->getId(), 'error' => $e->getMessage()]);
                throw new ReorganizationFailedException('The files were moved but the database could not be updated: run the recovery of operation #' . $operation->getId() . '.', 0, $e);
            }

            try {
                $operation->setState(SeasonFolderOperationState::done)->setFinished(new \DateTime());
                $this->entityManager->flush();
            } catch (\Throwable $e) {
                // Files and records are in place; only the journal could not be closed (it stays "db_saved")
                throw new ReorganizationFailedException('The operation was applied but its journal could not be closed: run the recovery of operation #' . $operation->getId() . ' to finish it.', 0, $e);
            }
            $this->auditLogger->notice('Season folder operation #{id} done', ['id' => $operation->getId()]);

            return $plan;
        });
    }

    /**
     * Build the plan. Must be called holding the guard (it probes the download locks).
     */
    public function plan(ReorganizationRequest $request): ReorganizationPlan
    {
        $kind = $request->getKind();
        $association = $this->seasonFolderRepository->findFresh($request->getTracker(), $request->getTrackerId());
        $current = $association ? ['library' => $association->getLibrary()->value, 'folder' => $association->getFolder(), 'offset' => $association->getEpisodeOffset(), 'parts' => $association->isParts()] : null;

        $errors = [];
        $warnings = [];
        $foldersToCreate = [];

        // Where the files go: a film has no offset (its parts are numbered by position, never offset)
        [$targetLibrary, $targetFolder, $offset] = match ($kind) {
            ReorganizationKind::create, ReorganizationKind::edit => [
                $request->getLibrary(),
                $this->normalizeFolder((string) $request->getFolder()),
                $request->getLibrary() === Library::films ? 0 : (int) $request->getOffset(),
            ],
            ReorganizationKind::delete_temp => [Library::series, $this->tempFolder, 0],
            ReorganizationKind::delete_keep => [null, null, null],
        };

        if ($kind === ReorganizationKind::create && $association !== null) {
            $errors[] = new ReorganizationIssue(ReorganizationIssue::ASSOCIATION_EXISTS, 'This anime already has a season folder: edit it instead.');
        }
        if ($kind !== ReorganizationKind::create && $association === null) {
            $errors[] = new ReorganizationIssue(ReorganizationIssue::ASSOCIATION_MISSING, 'This anime has no season folder.');
        }
        if ($targetFolder !== null) {
            [$folderErrors, $folderWarnings, $foldersToCreate] = $this->folderIssues($kind, $targetLibrary, $targetFolder);
            array_push($errors, ...$folderErrors);
            array_push($warnings, ...$folderWarnings);
            if (!$kind->isDelete()) {
                $warnings = [...$warnings, ...$this->sharedFolderWarnings($request, $targetLibrary, $targetFolder)];
            }
        }

        $seriesDownloads = $this->downloadRepository->findSeriesDownloads($request->getTracker(), $request->getTrackerId());
        $downloads = array_values(array_filter($seriesDownloads, static fn(EpisodeDownload $d): bool => !$d->getState()?->isRejected()));

        // The files of the other library must be readable too: a file that only looks missing would leave its record
        // pointing to a file that never moved
        if ($targetLibrary !== null && !$this->hasFolderError($errors)) {
            $others = [];
            foreach ($downloads as $download) {
                if ($download->getFolder() !== null && $download->getLibrary() !== $targetLibrary) {
                    $others[] = $download->getLibrary();
                }
            }
            $unreachable = $this->scanner->firstUnreachableReason($others);
            if ($unreachable !== null) {
                $errors[] = new ReorganizationIssue(ReorganizationIssue::LIBRARY_UNREACHABLE, $unreachable . ' No folder is created and nothing moves.');
            }
        }

        // A film in parts: each download is numbered by its position among the parts (see EpisodeNumberCalculator)
        $parts = [];
        if ($targetFolder !== null && $request->isParts() && !$kind->isDelete()) {
            $parts = $this->partNumbers($downloads);
            if ($parts === null) {
                $errors[] = new ReorganizationIssue(ReorganizationIssue::PART_NUMBER, 'Every provider episode of a film in parts must be a number, to number the parts in order.');
                $parts = [];
            }
        }

        $rows = [];
        foreach ($downloads as $download) {
            $rows[] = $targetFolder === null
                ? $this->keepRow($download)
                : $this->row($download, $targetLibrary, $targetFolder, $offset, $parts[(int) $download->getId()] ?? null);
        }
        if ($targetLibrary === Library::films && !$kind->isDelete()) {
            $warnings = [...$warnings, ...$this->partsWarnings($rows, $request->isParts())];
        }

        // The files without record of the folder that is left (episodes added by hand)
        $unowned = [];
        if ($kind === ReorganizationKind::edit && $association !== null && !$this->hasFolderError($errors)) {
            $shift = $targetLibrary === Library::films ? 0 : $offset - (int) $association->getEpisodeOffset();
            $unowned = $this->unownedFiles->of($association, $targetLibrary, $targetFolder, $shift);
            $this->selectUnownedFiles($unowned, $rows, $downloads, $request->getUnownedFiles());
        }

        if ($kind === ReorganizationKind::delete_temp && $association !== null) {
            $left = count($this->unownedFiles->of($association, $targetLibrary, $targetFolder, 0));
            if ($left > 0) {
                $warnings[] = new ReorganizationIssue(ReorganizationIssue::UNOWNED_FILES_LEFT, sprintf(
                    '%s in %s: only the files of the downloads go back to the temp folder.',
                    $left === 1 ? '1 video file without a record stays' : $left . ' video files without a record stay',
                    $association->getLibrary()->display($this->normalizeFolder((string) $association->getFolder())),
                ));
            }
        }

        // A deletion that keeps the files moves nothing
        if ($targetFolder !== null) {
            $this->checkConflicts($rows, $downloads, $unowned);
            // A library that cannot be read already refuses the operation
            $crossDevice = $this->hasFolderError($errors) ? null : $this->crossDeviceError($rows);
            if ($crossDevice !== null) {
                $errors[] = $crossDevice;
            }
        }
        // Not when the folder is refused (or the library cannot be read): nothing goes there
        if ($targetFolder !== null && !$kind->isDelete() && !$this->hasFolderError($errors)) {
            $warnings = [...$warnings, ...$this->overlapWarnings($rows, $targetLibrary, $targetFolder, $seriesDownloads, $unowned)];
        }

        if ($kind === ReorganizationKind::edit && $association !== null) {
            $misaligned = $this->countMisaligned($downloads, $association);
            if ($misaligned > 0) {
                $warnings[] = new ReorganizationIssue(ReorganizationIssue::MISALIGNED, sprintf(
                    '%d download(s) do not match the current folder and offset yet: they are aligned too.',
                    $misaligned,
                ));
            }
        }

        $plexmatch = null;
        // Films have no .plexmatch: Plex finds them by the "Title (Year)" folder
        if ($targetFolder !== null && !$kind->isDelete() && $targetLibrary === Library::series) {
            $plexmatch = $this->plexmatchPlan($request, $targetFolder);
            if ($plexmatch->getAction() === PlexmatchPlan::ACTION_KEEP && $plexmatch->getExisting() !== $plexmatch->getProposed() && $plexmatch->getProposed() !== null) {
                $warnings[] = new ReorganizationIssue(ReorganizationIssue::PLEXMATCH_DIFFERENT, sprintf(
                    'The series already has a .plexmatch with other content: it is kept (tick "replace" to write "%s").',
                    trim((string) $plexmatch->getProposed()),
                ));
            }
        }

        return new ReorganizationPlan($request, $current, $rows, $errors, $warnings,
            $this->fingerprint($request, $current, $rows, $errors, $warnings, $plexmatch, $foldersToCreate, $unowned), $plexmatch, $foldersToCreate, $unowned);
    }

    /**
     * The ".plexmatch" of the series folder: created when missing, replaced only when asked, never touched by
     * deletions (see the README, ".plexmatch").
     */
    private function plexmatchPlan(ReorganizationRequest $request, string $targetFolder): PlexmatchPlan
    {
        $seriesFolder = PlexmatchPlan::seriesFolderOf($targetFolder, $this->tempFolder);
        if ($seriesFolder === null) {
            $parent = Path::getDirectory($targetFolder);
            return new PlexmatchPlan($parent === '' ? '/' : $parent, PlexmatchPlan::ACTION_UNAVAILABLE, null, null,
                'The season folder must be inside a series folder (e.g. /Show/Stagione 2): the .plexmatch goes there.');
        }

        $existing = $this->files->read(Library::series, $seriesFolder, PlexmatchPlan::FILE_NAME);
        $title = $request->getPlexmatchTitle();
        if ($title === null || trim($title) === '') {
            return new PlexmatchPlan($seriesFolder, PlexmatchPlan::ACTION_SKIP, $existing, null, 'No title: no .plexmatch is written.');
        }

        $proposed = 'Title: ' . trim($title) . "\n";
        $action = match (true) {
            $existing === null => PlexmatchPlan::ACTION_CREATE,
            trim($existing) === trim($proposed) => PlexmatchPlan::ACTION_KEEP,
            $request->isPlexmatchReplace() => PlexmatchPlan::ACTION_REPLACE,
            default => PlexmatchPlan::ACTION_KEEP,
        };

        return new PlexmatchPlan($seriesFolder, $action, $existing, $proposed);
    }

    /**
     * A row of a deletion that keeps the files: nothing changes.
     */
    private function keepRow(EpisodeDownload $download): ReorganizationRow
    {
        return new ReorganizationRow(
            $download,
            $download->getLibrary(),
            (string) $download->getFolder(),
            $download->getFile(),
            $download->getEpisode(),
            $download->getEpisodes() ?? [],
            $download->getFile() === null ? ReorganizationRow::SOURCE_NO_FILE : ($this->files->exists($download->getLibrary(), (string) $download->getFolder(), $download->getFile()) ? ReorganizationRow::SOURCE_PRESENT : ReorganizationRow::SOURCE_MISSING),
        );
    }

    /**
     * The part number of each download of a film in parts (by id): the downloads marked as removed do not count. Null
     * when a provider episode is not a number.
     *
     * @param list<EpisodeDownload> $downloads the accepted downloads of the series
     * @return array<int, int>|null
     */
    private function partNumbers(array $downloads): ?array
    {
        $episodes = [];
        foreach ($downloads as $download) {
            if ($download->getRemovedAt() === null) {
                $episodes[(int) $download->getId()] = $download->getOriginalEpisode();
            }
        }

        return $this->calculator->partNumbers($episodes);
    }

    /**
     * The warnings of a film: parts whose names differ by more than "part<N>" (Plex would not join them), or several
     * downloads of a film that is not marked as a film in parts.
     *
     * @param list<ReorganizationRow> $rows
     * @return list<ReorganizationIssue>
     */
    private function partsWarnings(array $rows, bool $parts): array
    {
        $counted = array_values(array_filter($rows, static fn(ReorganizationRow $row): bool => $row->getDownload()->getRemovedAt() === null && $row->getTargetFile() !== null));
        if (!$parts) {
            return count($counted) > 1 ? [new ReorganizationIssue(ReorganizationIssue::PARTS_SUGGESTED, sprintf(
                'This film has %d downloads: if the provider split it in parts, mark it as a film in parts, so that Plex joins them.',
                count($counted),
            ))] : [];
        }
        $names = array_unique(array_map(static fn(ReorganizationRow $row): string => (string) preg_replace('/_part\d+(?=\.[^.]*$|$)/', '', (string) $row->getTargetFile()), $counted));

        return count($names) > 1 ? [new ReorganizationIssue(ReorganizationIssue::PARTS_DIFFER, sprintf(
            'The parts do not have the same name apart from "part<N>" (%s): Plex joins only parts whose names differ by that alone.',
            implode(', ', $names),
        ))] : [];
    }

    private function row(EpisodeDownload $download, Library $targetLibrary, string $targetFolder, int $offset, ?int $part = null): ReorganizationRow
    {
        $currentLibrary = $download->getLibrary();
        $currentFolder = (string) $download->getFolder();
        // A record without folder has no file (it would be resolved against the library root)
        $currentFile = $download->getFolder() === null ? null : $download->getFile();

        // Target numbering, always from the provider originals
        try {
            $numbering = $this->calculator->compute($download->getOriginalEpisode(), $download->getOriginalFile(), $offset, $part);
            $targetFile = $download->getOriginalFile() === null ? $currentFile : $numbering->getFile();
            $targetEpisode = $numbering->getEpisode();
            $targetNumbers = $numbering->getNumbers();
            $numberingWarnings = $numbering->getWarnings();
            $negative = null;
        } catch (InvalidEpisodeNumberException $e) {
            [$targetFile, $targetEpisode, $targetNumbers, $numberingWarnings, $negative] = [$currentFile, $download->getEpisode(), $download->getEpisodes() ?? [], [], $e->getMessage()];
        }

        $running = $this->downloadManager->isRunning($download);
        $status = match (true) {
            $running => ReorganizationRow::SOURCE_RUNNING,
            $currentFile === null => ReorganizationRow::SOURCE_NO_FILE,
            $this->files->exists($currentLibrary, $currentFolder, $currentFile) => ReorganizationRow::SOURCE_PRESENT,
            $this->files->exists($currentLibrary, $currentFolder, $currentFile . '.part') => ReorganizationRow::SOURCE_PARTIAL,
            default => ReorganizationRow::SOURCE_MISSING,
        };

        $row = new ReorganizationRow($download, $targetLibrary, $targetFolder, $targetFile, $targetEpisode, $targetNumbers, $status);

        if ($negative !== null) {
            $row->addError(ReorganizationIssue::NEGATIVE_EPISODE, $negative);
        }
        if ($running) {
            $row->addError(ReorganizationIssue::RUNNING, 'It is being downloaded right now: wait for it to finish.');
        }
        foreach ($numberingWarnings as $warning) {
            $row->addWarning($warning->value, match ($warning) {
                EpisodeNumberingWarning::missingMarker => 'No episode marker with a number in the file name: the name is kept.',
                EpisodeNumberingWarning::fileNumberMismatch => sprintf('The file name says episode %s, the provider says episode %s: the provider\'s number is used.', $this->calculator->parseFileName($download->getOriginalFile())?->number ?? '?', $download->getOriginalEpisode()),
                EpisodeNumberingWarning::unparsedEpisode => sprintf('The provider\'s episode number "%s" is not a number: nothing is offset.', $download->getOriginalEpisode()),
            });
        }

        // Files on disk: the episode and what yt-dlp or a redownload may have left next to it
        if ($currentFile !== null && $targetFile !== null) {
            foreach ($this->companionNames($download->getId(), $currentFile, $targetFile) as [$sourceName, $targetName]) {
                $stat = $this->files->stat($currentLibrary, $currentFolder, $sourceName);
                if ($stat !== null) {
                    $row->addFile(new ReorganizationFile($currentLibrary, $currentFolder, $sourceName, $targetLibrary, $targetFolder, $targetName, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']));
                }
            }
            $redownload = EpisodeDownloadManager::REDOWNLOAD_PREFIX . $download->getId() . '-' . $currentFile;
            if ($this->files->namesStartingWith($currentLibrary, $currentFolder, $currentFile . '.part-Frag') !== []
                || $this->files->namesStartingWith($currentLibrary, $currentFolder, $redownload . '.part-Frag') !== []) {
                $row->addError(ReorganizationIssue::FRAGMENTS, 'A half-downloaded fragmented file is next to it: retry the download first.');
            }
        }

        if ($status === ReorganizationRow::SOURCE_MISSING && $download->getState() === EpisodeDownloadState::completed) {
            $row->addWarning(ReorganizationIssue::SOURCE_MISSING, 'Completed, but the file is not on disk: only the record changes.');
        }

        $movesFiles = array_filter($row->getFiles(), static fn(ReorganizationFile $file) => $file->moves()) !== [];
        $changesFolder = $currentLibrary !== $targetLibrary || $currentFolder !== $targetFolder;
        $row->setAction(match (true) {
            $movesFiles && $changesFolder && $currentFile !== $targetFile => ReorganizationAction::move_rename,
            $movesFiles && $changesFolder => ReorganizationAction::move,
            $movesFiles => ReorganizationAction::rename,
            $row->changesRecord() => ReorganizationAction::db_only,
            default => ReorganizationAction::none,
        });

        return $row;
    }

    /**
     * The episode and its companions: yt-dlp partial files and a redownload in progress.
     *
     * @return list<array{0: string, 1: string}> source name => target name
     */
    private function companionNames(?int $downloadId, string $currentFile, string $targetFile): array
    {
        $redownload = EpisodeDownloadManager::REDOWNLOAD_PREFIX . $downloadId . '-';

        return [
            [$currentFile, $targetFile],
            [$currentFile . '.part', $targetFile . '.part'],
            [$currentFile . '.ytdl', $targetFile . '.ytdl'],
            [$redownload . $currentFile, $redownload . $targetFile],
            [$redownload . $currentFile . '.part', $redownload . $targetFile . '.part'],
            [$redownload . $currentFile . '.ytdl', $redownload . $targetFile . '.ytdl'],
        ];
    }

    /**
     * Choose the files without record that move with the season: the ones the user asked for, or the ones of the anime.
     * An asked file that cannot move blocks the operation, as a download does. Without a choice of the user such a file
     * stays where it is, with the reason: the operation then does what it did before these files were looked at.
     *
     * @param list<ReorganizationUnownedFile> $unowned
     * @param list<ReorganizationRow> $rows
     * @param list<EpisodeDownload> $downloads the downloads of the plan
     * @param list<string>|null $names the choice of the user
     */
    private function selectUnownedFiles(array $unowned, array $rows, array $downloads, ?array $names): void
    {
        if ($unowned === []) {
            return;
        }
        // A file at the name that a download without file gets is probably its file, renamed by hand: it stays, and the
        // operation is refused (target_exists) until a relink
        $missing = [];
        foreach ($rows as $row) {
            if ($row->getFiles() === [] && $row->getTargetFile() !== null) {
                $missing[self::pathKey($row->getTargetLibrary(), $row->getTargetFolder(), $row->getTargetFile())] = true;
            }
        }
        foreach ($unowned as $file) {
            $source = self::pathKey($file->getFile()->getSourceLibrary(), $file->getFile()->getSourceFolder(), $file->getName());
            $file->setSelected($names === null ? $file->isOwn() && !isset($missing[$source]) : in_array($file->getName(), $names, true));
        }
        // Every file goes to the same folder
        $owners = [];
        foreach ($this->downloadRepository->findByFolder($unowned[0]->getFile()->getTargetLibrary(), $unowned[0]->getFile()->getTargetFolder()) as $download) {
            if ($download->getFile() !== null && !in_array($download, $downloads, true) && !$download->getState()?->isRejected()) {
                $owners[$download->getFile()] = $download->getId();
            }
        }
        // A file that stays keeps its name taken, which can stop another one: again until every file left can move
        do {
            $stopped = $this->unownedConflicts($unowned, $rows, $owners);
            foreach ($stopped as [$file, $issue]) {
                $file->addIssue($issue);
                $file->setSelected($names !== null);
            }
        } while ($names === null && $stopped !== []);
    }

    /**
     * The chosen files without record that cannot move, each with the first reason. The names the plan frees and the ones
     * its downloads get count as after the operation.
     *
     * @param list<ReorganizationUnownedFile> $unowned
     * @param list<ReorganizationRow> $rows
     * @param array<string, int> $owners the downloads outside the plan, by their file name in the target folder
     * @return list<array{0: ReorganizationUnownedFile, 1: ReorganizationIssue}>
     */
    private function unownedConflicts(array $unowned, array $rows, array $owners): array
    {
        $leaving = $this->leavingPaths($rows, $unowned);
        $taken = [];
        foreach ($rows as $row) {
            if ($row->getTargetFile() !== null) {
                $taken[self::pathKey($row->getTargetLibrary(), $row->getTargetFolder(), $row->getTargetFile())] = $row->getDownload()->getId();
            }
        }
        $targets = [];
        $selected = array_filter($unowned, static fn(ReorganizationUnownedFile $file): bool => $file->isSelected());
        foreach ($selected as $file) {
            $key = self::pathKey($file->getFile()->getTargetLibrary(), $file->getFile()->getTargetFolder(), $file->getFile()->getTargetName());
            $targets[$key] = ($targets[$key] ?? 0) + 1;
        }

        $stopped = [];
        foreach ($selected as $file) {
            $move = $file->getFile();
            [$library, $folder, $name] = [$move->getTargetLibrary(), $move->getTargetFolder(), $move->getTargetName()];
            $key = self::pathKey($library, $folder, $name);
            $issue = match (true) {
                $file->getObstacle() !== null => $file->getObstacle(),
                $move->crossesLibraries() && $this->roots->sameFilesystem() !== true => new ReorganizationIssue(ReorganizationIssue::CROSS_DEVICE, 'The two libraries are not on the same disk (or one of them cannot be read).'),
                isset($taken[$key]) => new ReorganizationIssue(ReorganizationIssue::DUPLICATE_TARGET, sprintf('Download #%d gets the name %s.', $taken[$key], $name)),
                $targets[$key] > 1 => new ReorganizationIssue(ReorganizationIssue::DUPLICATE_TARGET, sprintf('%d files would get the name %s.', $targets[$key], $name)),
                isset($owners[$name]) => new ReorganizationIssue(ReorganizationIssue::TARGET_OWNED, sprintf('%s belongs to download #%d.', $name, $owners[$name])),
                !isset($leaving[$key]) && $this->files->exists($library, $folder, $name) => new ReorganizationIssue(ReorganizationIssue::TARGET_EXISTS, sprintf('%s already exists on disk.', $library->display($folder, $name))),
                default => null,
            };
            if ($issue !== null) {
                $stopped[] = [$file, $issue];
            }
        }

        return $stopped;
    }

    /**
     * The paths that the files of the plan leave free.
     *
     * @param list<ReorganizationRow> $rows
     * @param list<ReorganizationUnownedFile> $unowned
     * @return array<string, true> by pathKey()
     */
    private function leavingPaths(array $rows, array $unowned): array
    {
        $leaving = [];
        foreach ($this->filesOf($rows, $unowned) as [$file]) {
            if ($file->moves()) {
                $leaving[self::pathKey($file->getSourceLibrary(), $file->getSourceFolder(), $file->getSourceName())] = true;
            }
        }

        return $leaving;
    }

    /**
     * Every file of the plan on disk, with the id of its download (null for a chosen file without record).
     *
     * @param list<ReorganizationRow> $rows
     * @param list<ReorganizationUnownedFile> $unowned
     * @return iterable<array{0: ReorganizationFile, 1: ?int}>
     */
    private function filesOf(array $rows, array $unowned): iterable
    {
        foreach ($rows as $row) {
            foreach ($row->getFiles() as $file) {
                yield [$file, $row->getDownload()->getId()];
            }
        }
        foreach ($unowned as $file) {
            if ($file->isSelected()) {
                yield [$file->getFile(), null];
            }
        }
    }

    /**
     * Conflicts between the rows, the disk and the other downloads (blocking errors).
     *
     * @param list<ReorganizationRow> $rows
     * @param list<EpisodeDownload> $downloads the downloads of the plan
     * @param list<ReorganizationUnownedFile> $unowned
     */
    private function checkConflicts(array $rows, array $downloads, array $unowned): void
    {
        $leaving = $this->leavingPaths($rows, $unowned);

        $targets = [];
        $sources = [];
        foreach ($rows as $row) {
            $download = $row->getDownload();

            // Two records on the same file (D9), in the plan or outside it (another series would point to nothing)
            if ($download->getFolder() !== null && $download->getFile() !== null) {
                $sources[self::pathKey($download->getLibrary(), $download->getFolder(), $download->getFile())][] = $row;
                foreach ($this->downloadRepository->findByFolderAndFile($download->getLibrary(), $download->getFolder(), $download->getFile()) as $other) {
                    if (!in_array($other, $downloads, true) && !$other->getState()?->isRejected()) {
                        $row->addError(ReorganizationIssue::DUPLICATE_SOURCE, sprintf('Download #%d, of another anime, points to the same file: keep only one.', $other->getId()));
                    }
                }
            }

            $targetFile = $row->getTargetFile();
            if ($targetFile === null) {
                continue;
            }
            $targetLibrary = $row->getTargetLibrary();
            $targetPath = $targetLibrary->display($row->getTargetFolder());
            $targets[self::pathKey($targetLibrary, $row->getTargetFolder(), $targetFile)][] = $row;

            // Another record already uses the target name
            foreach ($this->downloadRepository->findByFolderAndFile($targetLibrary, $row->getTargetFolder(), $targetFile) as $owner) {
                if (!in_array($owner, $downloads, true) && !$owner->getState()?->isRejected()) {
                    $row->addError(ReorganizationIssue::TARGET_OWNED, sprintf('%s belongs to download #%d.', $targetFile, $owner->getId()));
                }
            }

            // Something already on disk at the target names that the plan does not move away
            $ownTargets = [];
            foreach ($row->getFiles() as $file) {
                $ownTargets[$file->getTargetName()] = $file;
            }
            if ($this->files->namesStartingWith($targetLibrary, $row->getTargetFolder(), $targetFile . '.part-Frag') !== []) {
                $row->addError(ReorganizationIssue::FOREIGN_PARTIAL, sprintf('Fragments of a half-downloaded %s are in %s.', $targetFile, $targetPath));
            }
            foreach ($this->companionNames($download->getId(), $download->getFile() ?? $targetFile, $targetFile) as [, $targetName]) {
                $key = self::pathKey($targetLibrary, $row->getTargetFolder(), $targetName);
                $mine = isset($ownTargets[$targetName]) && !$ownTargets[$targetName]->moves();
                if ($mine || isset($leaving[$key]) || !$this->files->exists($targetLibrary, $row->getTargetFolder(), $targetName)) {
                    continue;
                }
                if ($targetName === $targetFile) {
                    $row->addError(ReorganizationIssue::TARGET_EXISTS, sprintf('%s already exists on disk.', $targetLibrary->display($row->getTargetFolder(), $targetName)));
                } else {
                    $row->addError(ReorganizationIssue::FOREIGN_PARTIAL, sprintf('%s, a partial file of another download, is in the way.', $targetLibrary->display($row->getTargetFolder(), $targetName)));
                }
            }
        }

        foreach ($targets as $sameTarget) {
            if (count($sameTarget) > 1) {
                foreach ($sameTarget as $row) {
                    $row->addError(ReorganizationIssue::DUPLICATE_TARGET, sprintf('%d downloads would get the name %s.', count($sameTarget), $row->getTargetFile()));
                }
            }
        }
        foreach ($sources as $sameSource) {
            if (count($sameSource) > 1) {
                foreach ($sameSource as $row) {
                    $row->addError(ReorganizationIssue::DUPLICATE_SOURCE, sprintf('%d records point to %s: keep only one.', count($sameSource), $row->getDownload()->getFile()));
                }
            }
        }
    }

    /**
     * The key of a file in one library, for the maps of checkConflicts(): the same path in the two libraries is two
     * different files.
     */
    private static function pathKey(Library $library, string $folder, string $name): string
    {
        return $library->value . "\0" . $folder . "\0" . $name;
    }

    /**
     * A file of the plan moving between the two libraries needs them on one filesystem: a move is link() + unlink(),
     * never a copy. The devices are read now (LibraryRoots::sameFilesystem()), not the ones of the files.
     *
     * @param list<ReorganizationRow> $rows
     */
    private function crossDeviceError(array $rows): ?ReorganizationIssue
    {
        foreach ($rows as $row) {
            foreach ($row->getFiles() as $file) {
                if ($file->crossesLibraries() && $this->roots->sameFilesystem() !== true) {
                    return new ReorganizationIssue(ReorganizationIssue::CROSS_DEVICE,
                        'The series library and the films library are not on the same disk (or one of them cannot be read): files cannot be moved between them. Nothing is copied.');
                }
            }
        }

        return null;
    }

    /**
     * Errors and warnings about the target folder, and the folders the operation creates.
     *
     * A create or edit may target a folder that does not exist yet: it is created, with every missing parent (see the
     * README, "Season folders"). Since a typo no longer fails with "does not exist", the folders to create are always
     * shown as a warning, and a new series folder gets a warning of its own. A deletion to the temp folder needs it.
     *
     * @return array{0: list<ReorganizationIssue>, 1: list<ReorganizationIssue>, 2: list<string>} errors, warnings, folders to create
     */
    private function folderIssues(ReorganizationKind $kind, Library $library, string $folder): array
    {
        $error = static fn(string $code, string $message): array => [[new ReorganizationIssue($code, $message)], [], []];

        if ($kind->isDelete()) {
            return $this->files->isDirectory($library, $folder)
                ? [[], [], []]
                : $error(ReorganizationIssue::FOLDER_MISSING, sprintf('The folder %s does not exist.', $folder));
        }

        if (mb_strlen($folder) > 255) {
            return $error(ReorganizationIssue::FOLDER_NOT_ALLOWED, 'The folder path is longer than 255 characters.');
        }
        if ($folder === '/' || $folder === '') {
            return $error(ReorganizationIssue::FOLDER_NOT_ALLOWED, $library === Library::films
                ? 'The root of the films library cannot be a film folder: each film has its own "Title (Year)" folder.'
                : 'The library root cannot be a season folder.');
        }
        if ($library === Library::series && Path::isBasePath($this->tempFolder, $folder)) {
            return $error(ReorganizationIssue::FOLDER_NOT_ALLOWED, sprintf('The temp folder %s (or a folder inside it) cannot be a season folder.', $this->tempFolder));
        }
        // An unmounted disk leaves an empty mount point: never create the library again inside it, nor rewrite the
        // records of files that only seem missing. The folder of the films library itself is never created, and an
        // empty one says nothing about the disk: the series library, on the same disk, is checked with it.
        $unreachable = $this->scanner->firstUnreachableReason($library === Library::films ? [Library::series, Library::films] : [$library]);
        if ($unreachable !== null) {
            return $error(ReorganizationIssue::LIBRARY_UNREACHABLE, $unreachable . ' No folder is created and nothing moves.');
        }
        if ($this->files->isDirectory($library, $folder)) {
            return [[], [], []];
        }
        $blocking = $this->files->blockingComponent($library, $folder);
        if ($blocking !== null) {
            return $error(ReorganizationIssue::FOLDER_NOT_ALLOWED, sprintf('%s exists and is not a folder.', $library->display($blocking)));
        }

        $missing = $this->files->missingFolders($library, $folder);
        $errors = [];
        foreach ($missing as $new) {
            $segment = substr($new, strrpos($new, '/') + 1);
            $why = self::folderNameError($segment);
            if ($why !== null) {
                $errors[] = new ReorganizationIssue(ReorganizationIssue::FOLDER_NOT_ALLOWED, sprintf('The folder name "%s" %s.', $segment, $why));
            }
        }
        // The deepest existing folder, once links are resolved, must be inside the library
        $existing = Path::getDirectory($missing[0]);
        if (!$this->files->isInsideLibrary($library, $existing === '' ? '/' : $existing)) {
            $errors[] = new ReorganizationIssue(ReorganizationIssue::FOLDER_NOT_ALLOWED, sprintf('%s leads outside the library (a symbolic link): no folder is created there.', $existing));
        }
        if ($errors !== []) {
            return [$errors, [], []];
        }

        $warnings = [];
        foreach ($missing as $new) {
            $variant = $this->files->caseVariantOf($library, $new);
            if ($variant !== null) {
                $warnings[] = new ReorganizationIssue(ReorganizationIssue::FOLDER_CASE, sprintf(
                    '%s does not exist, but %s does: the names differ only by case, and on disk they are two different folders.',
                    $new,
                    $variant,
                ));
            }
        }
        // A film folder is not in a series folder
        $seriesFolder = $library === Library::series ? PlexmatchPlan::seriesFolderOf($folder, $this->tempFolder) : null;
        if ($seriesFolder !== null && in_array($seriesFolder, $missing, true)) {
            $warnings[] = new ReorganizationIssue(ReorganizationIssue::SERIES_FOLDER_CREATED, sprintf(
                'The series folder %s does not exist: it is created. If the series already has a folder (with another spelling), choose that one instead.',
                $seriesFolder,
            ));
        }
        $warnings[] = new ReorganizationIssue(ReorganizationIssue::FOLDER_CREATED, sprintf('Will be created: %s.', implode(', ', array_map($library->display(...), $missing))));

        return [[], $warnings, $missing];
    }

    /**
     * Why a new folder name is refused, or null: names the library would hide (the library check skips hidden
     * folders), names whose end is easy to miss or is dropped by some systems (a trailing space or dot), and names with
     * control characters or a backslash. Other characters (":", "?"...) are allowed: they are valid on the library's
     * filesystem.
     */
    public static function folderNameError(string $segment): ?string
    {
        return match (true) {
            $segment === '' => 'is empty',
            !mb_check_encoding($segment, 'UTF-8') => 'is not valid UTF-8',
            str_starts_with($segment, '.') => 'starts with a dot (a hidden folder)',
            (bool) preg_match('/[\x00-\x1F\x7F\\\\]/', $segment) => 'contains a control character or a backslash',
            (bool) preg_match('/[ .]$/', $segment) => 'ends with a space or a dot',
            strlen($segment) > 255 => 'is longer than 255 bytes',
            default => null,
        };
    }

    /**
     * @return list<ReorganizationIssue>
     */
    private function sharedFolderWarnings(ReorganizationRequest $request, Library $library, string $folder): array
    {
        $warnings = [];
        foreach ($this->seasonFolderRepository->findBy(['library' => $library, 'folder' => $folder]) as $other) {
            if ($other->getFolder() !== $folder || ($other->getTracker() === $request->getTracker() && $other->getId() === $request->getTrackerId())) {
                continue;
            }
            // The episode numbers themselves are checked by overlapWarnings()
            $warnings[] = new ReorganizationIssue(ReorganizationIssue::SHARED_FOLDER, sprintf(
                'The folder is also used by %s #%d (offset %d).',
                $other->getTracker(),
                $other->getId(),
                $other->getEpisodeOffset(),
            ));
        }

        return $warnings;
    }

    /**
     * @param list<ReorganizationIssue> $errors
     */
    private function hasFolderError(array $errors): bool
    {
        foreach ($errors as $error) {
            if (in_array($error->getCode(), [ReorganizationIssue::FOLDER_NOT_ALLOWED, ReorganizationIssue::LIBRARY_UNREACHABLE], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Episode numbers the anime would share with something else in the target folder: another anime's records (the
     * removed ones included) or files without record (see FolderEpisodeNumbers). Plex would show two episodes with
     * the same number, so every row says which numbers clash, and the plan gets one warning per other anime (or for
     * the files without record). A warning, not an error: two parts of a season may share a folder on purpose, and a
     * clash of file names is already blocking (target_exists, target_owned).
     *
     * The messages list the numbers in order and the others in the order FolderEpisodeNumbers gives them (records by
     * id, then files by name): they enter the fingerprint, so they must not change between preview and execution.
     *
     * @param list<ReorganizationRow> $rows
     * @param list<EpisodeDownload> $own every download of the anime, refused ones included
     * @param list<ReorganizationUnownedFile> $unowned the chosen ones count as episodes of the anime
     * @return list<ReorganizationIssue>
     */
    private function overlapWarnings(array $rows, Library $library, string $folder, array $own, array $unowned): array
    {
        $unowned = array_filter($unowned, static fn(ReorganizationUnownedFile $file): bool => $file->isSelected());
        $renamed = [];
        foreach ($unowned as $file) {
            if ($file->getFile()->getSourceLibrary() === $library && $file->getFile()->getSourceFolder() === $folder) {
                $renamed[$file->getName()] = true;
            }
        }
        // A chosen file already in the folder leaves its number
        $taken = array_filter($this->folderNumbers->taken($library, $folder, $own), static fn(TakenEpisodes $entry): bool => $entry->isRecord() || !isset($renamed[$entry->file]));
        if ($taken === []) {
            return [];
        }

        $mine = [];
        foreach ($unowned as $file) {
            foreach ($file->getTargetNumbers() as $number) {
                $mine[self::numberKey($number)] = $number;
            }
        }
        foreach ($rows as $row) {
            foreach ($row->getTargetNumbers() as $number) {
                $mine[self::numberKey($number)] = $number;
            }
        }

        // Plan level: the numbers shared with each other anime (or with the files without record)
        $clashes = [];
        foreach ($taken as $entry) {
            $owner = match (true) {
                !$entry->isRecord() => 'files without record',
                $entry->tracker !== null => sprintf('%s #%d', $entry->tracker, $entry->trackerId),
                default => sprintf('download #%d', $entry->downloadId),
            };
            foreach ($entry->numbers as $number) {
                if (isset($mine[self::numberKey($number)])) {
                    $clashes[$owner][self::numberKey($number)] = $number;
                }
            }
        }
        $warnings = [];
        foreach ($clashes as $owner => $numbers) {
            sort($numbers);
            $warnings[] = new ReorganizationIssue(ReorganizationIssue::EPISODE_OVERLAP, sprintf(
                '%s %s already used in %s by %s: Plex would show two episodes with the same number. Check the offset.',
                count($numbers) === 1 ? 'Episode' : 'Episodes',
                self::numberList($numbers) . (count($numbers) === 1 ? ' is' : ' are'),
                $library->display($folder),
                $owner,
            ));
        }

        // Row level: who uses each number of the row
        $byNumber = [];
        foreach ($taken as $entry) {
            foreach ($entry->numbers as $number) {
                $byNumber[self::numberKey($number)][] = $entry;
            }
        }
        foreach ([...$rows, ...$unowned] as $row) {
            $users = [];
            foreach ($row->getTargetNumbers() as $number) {
                foreach ($byNumber[self::numberKey($number)] ?? [] as $entry) {
                    $users[$entry->describe()] = true;
                }
            }
            if ($users !== []) {
                $row->addWarning(ReorganizationIssue::EPISODE_OVERLAP, sprintf(
                    'Episode %s is already used in this folder by %s.',
                    $row->getTargetEpisode(),
                    implode(', ', array_keys($users)),
                ));
            }
        }

        return $warnings;
    }

    /**
     * One key per number: 13 and 13.0 are the same episode
     */
    private static function numberKey(int|float $number): string
    {
        return floor($number) == $number ? (string) (int) $number : (string) $number;
    }

    /**
     * "13, 14, 15", at most 10 numbers then "…"
     *
     * @param list<int|float> $numbers sorted
     */
    private static function numberList(array $numbers): string
    {
        $shown = array_map(self::numberKey(...), array_slice($numbers, 0, 10));

        return implode(', ', $shown) . (count($numbers) > 10 ? ', …' : '');
    }

    /**
     * Downloads whose folder, file or episode differ from what the current association gives.
     *
     * @param list<EpisodeDownload> $downloads
     */
    private function countMisaligned(array $downloads, SeasonFolder $association): int
    {
        $parts = $association->namesParts() ? $this->partNumbers($downloads) ?? [] : [];
        $count = 0;
        foreach ($downloads as $download) {
            try {
                $numbering = $this->calculator->compute($download->getOriginalEpisode(), $download->getOriginalFile(), (int) $association->getEpisodeOffset(), $parts[(int) $download->getId()] ?? null);
            } catch (InvalidEpisodeNumberException) {
                $count++;
                continue;
            }
            $expectedFile = $download->getOriginalFile() === null ? $download->getFile() : $numbering->getFile();
            if ($download->getLibrary() !== $association->getLibrary() || $download->getFolder() !== $association->getFolder() || $download->getFile() !== $expectedFile || $download->getEpisode() !== $numbering->getEpisode()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Write the journal before touching any file.
     */
    private function prepare(ReorganizationPlan $plan): SeasonFolderOperation
    {
        $request = $plan->getRequest();
        $operation = new SeasonFolderOperation($request->getKind(), $request->getTracker(), $request->getTrackerId(), bin2hex(random_bytes(8)));

        $moves = [];
        $n = 0;
        foreach ($this->filesOf($plan->getRows(), $plan->getSelectedUnownedFiles()) as [$file, $downloadId]) {
            if (!$file->moves()) {
                continue;
            }
            $moves[] = [
                'download_id' => $downloadId,
                'source_library' => $file->getSourceLibrary()->value,
                'source_folder' => $file->getSourceFolder(),
                'source_name' => $file->getSourceName(),
                'temp_folder' => $file->getTargetFolder(),
                'temp_name' => self::TEMP_PREFIX . $operation->getToken() . '-' . $n++,
                'target_folder' => $file->getTargetFolder(),
                'target_name' => $file->getTargetName(),
                'dev' => $file->getDev(),
                'ino' => $file->getIno(),
                'size' => $file->getSize(),
            ];
        }

        // Before any folder is created: an undo removes them again (and the .plexmatch written in a new series folder)
        $plexmatch = $plan->getPlexmatch();
        $operation->setCreatedFolders($plan->getFoldersToCreate())
            ->setCreatedPlexmatch($plexmatch?->getAction() === PlexmatchPlan::ACTION_CREATE && in_array($plexmatch->getFolder(), $plan->getFoldersToCreate(), true)
                ? ['folder' => $plexmatch->getFolder(), 'content' => (string) $plexmatch->getProposed()]
                : null);

        // The library of the temporary names, the targets, the folders created and the .plexmatch
        $operation->setLibrary($request->getKind() === ReorganizationKind::delete_temp ? Library::series : $request->getLibrary());
        $operation->setMoves($moves)
            ->setBefore($plan->getCurrent())
            ->setAfter($request->getKind()->isDelete() ? null : ['library' => $request->getLibrary()->value, 'folder' => $this->normalizeFolder((string) $request->getFolder()), 'offset' => self::offsetOf($request), 'parts' => $request->isParts()]);
        $this->entityManager->persist($operation);
        $this->entityManager->flush();

        $this->auditLogger->notice('Season folder operation #{id} prepared: {kind} {tracker}:{trackerId}', [
            'id' => $operation->getId(),
            'kind' => $request->getKind()->value,
            'library' => $operation->getLibrary()->value,
            'tracker' => $request->getTracker(),
            'trackerId' => $request->getTrackerId(),
            'before' => $operation->getBefore(),
            'after' => $operation->getAfter(),
            'moves' => $moves,
            'created_folders' => $plan->getFoldersToCreate(),
        ]);

        return $operation;
    }

    /**
     * The folders the target needs, top-down, each with LibraryFiles::FOLDER_MODE.
     *
     * @throws ReorganizationFileException
     */
    private function createFolders(SeasonFolderOperation $operation): void
    {
        $library = $operation->getLibrary();
        foreach ($operation->getCreatedFolders() as $folder) {
            $this->files->createFolder($library, $folder);
            // Saved at once: an undo removes only the folders whose inode it knows (never one it did not create)
            $ino = $this->files->folderInode($library, $folder);
            if ($ino !== null) {
                $operation->markFolderCreated($folder, $ino);
                $this->entityManager->flush();
            }
            $this->auditLogger->notice('Season folder operation #{id}: folder {folder} created', ['id' => $operation->getId(), 'folder' => $folder]);
        }
    }

    /**
     * Sources to temporary names, then temporary names to targets. Never overwrites.
     *
     * @throws ReorganizationFileException
     */
    private function moveFiles(SeasonFolderOperation $operation): void
    {
        $library = $operation->getLibrary();
        foreach ($operation->getMoves() as $move) {
            $this->files->move(SeasonFolderOperation::sourceLibraryOf($move), $move['source_folder'], $move['source_name'], $library, $move['temp_folder'], $move['temp_name']);
        }
        foreach ($operation->getMoves() as $move) {
            $this->files->move($library, $move['temp_folder'], $move['temp_name'], $library, $move['target_folder'], $move['target_name']);
        }
    }

    /**
     * Make the moves (and the .plexmatch) durable before the records point to them (see LibraryFiles::sync()).
     *
     * @throws ReorganizationFileException
     */
    private function syncFiles(SeasonFolderOperation $operation, ?PlexmatchPlan $plexmatch = null): void
    {
        $move = $operation->getMoves()[0] ?? null;
        $createdFolders = $operation->getCreatedFolders();
        $library = $operation->getLibrary();
        if ($move !== null) {
            $this->files->sync($library, $move['target_folder'], $move['target_name']);
        } elseif ($plexmatch?->writes()) {
            $this->files->sync($library, $plexmatch->getFolder(), PlexmatchPlan::FILE_NAME);
        } elseif ($createdFolders !== []) {
            // Only folders were created (a series with no download yet)
            $this->files->syncFolder($library, $createdFolders[array_key_last($createdFolders)]);
        }
    }

    /**
     * Create or replace the series ".plexmatch" (after the files: a failure undoes the operation like a file error).
     *
     * @throws ReorganizationFileException
     */
    private function writePlexmatch(?PlexmatchPlan $plexmatch, SeasonFolderOperation $operation): void
    {
        if ($plexmatch === null || !$plexmatch->writes()) {
            return;
        }

        // Only in the series library
        if ($plexmatch->getAction() === PlexmatchPlan::ACTION_CREATE) {
            $this->files->create(Library::series, $plexmatch->getFolder(), PlexmatchPlan::FILE_NAME, (string) $plexmatch->getProposed());
        } else {
            $this->files->replace(Library::series, $plexmatch->getFolder(), PlexmatchPlan::FILE_NAME, (string) $plexmatch->getProposed(), self::TEMP_PREFIX . $operation->getToken() . '-plexmatch');
        }

        $this->auditLogger->notice('Season folder operation #{id}: .plexmatch {action} in {folder}', [
            'id' => $operation->getId(),
            'action' => $plexmatch->getAction(),
            'folder' => $plexmatch->getFolder(),
            'previous' => $plexmatch->getExisting(),
            'content' => $plexmatch->getProposed(),
        ]);
    }

    /**
     * Records, association and journal state in one transaction.
     */
    private function saveRecords(ReorganizationPlan $plan, SeasonFolderOperation $operation): void
    {
        $request = $plan->getRequest();

        $this->entityManager->wrapInTransaction(function () use ($plan, $request, $operation): void {
            if ($request->getKind() !== ReorganizationKind::delete_keep) {
                foreach ($plan->getRows() as $row) {
                    if (!$row->changesRecord()) {
                        continue;
                    }
                    $row->getDownload()
                        ->setLibrary($row->getTargetLibrary())
                        ->setFolder($row->getTargetFolder())
                        ->setFile($row->getTargetFile())
                        ->setEpisode($row->getTargetEpisode())
                        ->setEpisodes($row->getTargetNumbers());
                }
            }

            $association = $this->seasonFolderRepository->findFresh($request->getTracker(), $request->getTrackerId());
            match ($request->getKind()) {
                ReorganizationKind::create => $this->entityManager->persist(new SeasonFolder()
                    ->setId($request->getTrackerId())
                    ->setTracker($request->getTracker())
                    ->setLibrary($request->getLibrary())
                    ->setFolder($this->normalizeFolder((string) $request->getFolder()))
                    ->setEpisodeOffset(self::offsetOf($request))
                    ->setParts($request->isParts())),
                ReorganizationKind::edit => $association
                    ?->setLibrary($request->getLibrary())
                    ->setFolder($this->normalizeFolder((string) $request->getFolder()))
                    ->setEpisodeOffset(self::offsetOf($request))
                    ->setParts($request->isParts()),
                ReorganizationKind::delete_keep, ReorganizationKind::delete_temp => $association !== null ? $this->entityManager->remove($association) : null,
            };

            $operation->setState(SeasonFolderOperationState::db_saved);
            $this->entityManager->flush();
        });
    }

    /**
     * The offset saved for a create or edit: always 0 in the films library.
     */
    private static function offsetOf(ReorganizationRequest $request): int
    {
        return $request->getLibrary() === Library::films ? 0 : (int) $request->getOffset();
    }

    /**
     * "Show/Stagione 1/" -> "/Show/Stagione 1"
     */
    public function normalizeFolder(string $folder): string
    {
        $folder = Path::canonicalize('/' . trim($folder));

        return $folder === '' ? '/' : $folder;
    }

    /**
     * @param array{folder: ?string, offset: ?int}|null $current
     * @param list<ReorganizationRow> $rows
     * @param list<ReorganizationIssue> $errors
     * @param list<ReorganizationIssue> $warnings
     * @param list<ReorganizationUnownedFile> $unowned
     */
    private function fingerprint(ReorganizationRequest $request, ?array $current, array $rows, array $errors, array $warnings, ?PlexmatchPlan $plexmatch, array $foldersToCreate, array $unowned): string
    {
        $data = [
            // A folder created by hand between the preview and "Apply" changes what the operation does
            'folders_to_create' => $foldersToCreate,
            'plexmatch' => $plexmatch?->toArray(),
            'request' => $request->toArray(),
            'current' => $current,
            'errors' => array_map(static fn(ReorganizationIssue $i) => $i->toArray(), $errors),
            'warnings' => array_map(static fn(ReorganizationIssue $i) => $i->toArray(), $warnings),
            'rows' => array_map(static fn(ReorganizationRow $row) => [
                $row->toArray(),
                $row->getDownload()->getEpisodes(),
                array_map(static fn(ReorganizationFile $f) => [$f->getDev(), $f->getIno(), $f->getMtime()], $row->getFiles()),
            ], $rows),
            'unowned_files' => array_map(static fn(ReorganizationUnownedFile $file) => [
                $file->toArray(), $file->getFile()->getDev(), $file->getFile()->getIno(), $file->getFile()->getMtime(),
            ], $unowned),
        ];

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
