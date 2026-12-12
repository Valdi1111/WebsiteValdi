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
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationAction;
use App\AnimeBundle\Model\Reorganization\ReorganizationFile;
use App\AnimeBundle\Model\Reorganization\ReorganizationIssue;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\ReorganizationPlan;
use App\AnimeBundle\Model\Reorganization\ReorganizationRequest;
use App\AnimeBundle\Model\Reorganization\ReorganizationRow;
use App\AnimeBundle\Model\Reorganization\SeasonFolderOperationState;
use App\AnimeBundle\Repository\EpisodeDownloadRepository;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeLibraryGuard;
use App\AnimeBundle\Service\EpisodeDownloadManager;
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
 * 1. the journal (season_folder_operation) is written with every file to move, its temporary name and its inode;
 * 2. every file goes to a unique temporary name in its target folder (".reorg-<token>-<n>");
 * 3. every temporary name becomes the target name with link() + unlink(): link() never overwrites; then the disk
 *    journal is committed (fsync), so the records never point to names a power loss could undo;
 * 4. records, association and journal state ("db_saved") are saved in one transaction;
 * 5. the journal is closed ("done").
 * A file error in 2–3 undoes the moves at once. If the process dies, or the database fails, the operation stays
 * pending and blocks the library until SeasonFolderRecovery runs.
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
                $this->moveFiles($operation);
                $this->writePlexmatch($plan->getPlexmatch(), $operation);
                $this->syncFiles($operation, $plan->getPlexmatch());
            } catch (ReorganizationFileException $e) {
                $operation->setError($e->getMessage());
                $problems = $this->recovery->recover($operation);
                $this->auditLogger->error('Season folder operation #{id} failed: {error}', ['id' => $operation->getId(), 'error' => $e->getMessage(), 'problems' => $problems]);
                throw new ReorganizationFailedException($problems === []
                    ? 'A file could not be moved, so the operation was undone: ' . $e->getMessage()
                    : 'A file could not be moved and the operation could not be fully undone: ' . implode(' ', $problems));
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
        $current = $association ? ['folder' => $association->getFolder(), 'offset' => $association->getEpisodeOffset()] : null;

        $errors = [];
        $warnings = [];

        // Where the files go
        [$targetFolder, $offset] = match ($kind) {
            ReorganizationKind::create, ReorganizationKind::edit => [$this->normalizeFolder((string) $request->getFolder()), (int) $request->getOffset()],
            ReorganizationKind::delete_temp => [$this->tempFolder, 0],
            ReorganizationKind::delete_keep => [null, null],
        };

        if ($kind === ReorganizationKind::create && $association !== null) {
            $errors[] = new ReorganizationIssue(ReorganizationIssue::ASSOCIATION_EXISTS, 'This anime already has a season folder: edit it instead.');
        }
        if ($kind !== ReorganizationKind::create && $association === null) {
            $errors[] = new ReorganizationIssue(ReorganizationIssue::ASSOCIATION_MISSING, 'This anime has no season folder.');
        }
        if ($targetFolder !== null) {
            array_push($errors, ...$this->folderErrors($kind, $targetFolder));
            if (!$kind->isDelete()) {
                $warnings = [...$warnings, ...$this->sharedFolderWarnings($request, $targetFolder)];
            }
        }

        $downloads = array_values(array_filter(
            $this->downloadRepository->findSeriesDownloads($request->getTracker(), $request->getTrackerId()),
            static fn(EpisodeDownload $d): bool => !$d->getState()?->isRejected(),
        ));

        $rows = [];
        foreach ($downloads as $download) {
            $rows[] = $targetFolder === null
                ? $this->keepRow($download)
                : $this->row($download, $targetFolder, $offset);
        }

        // A deletion that keeps the files moves nothing
        if ($targetFolder !== null) {
            $this->checkConflicts($rows, $downloads);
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
        if ($targetFolder !== null && !$kind->isDelete()) {
            $plexmatch = $this->plexmatchPlan($request, $targetFolder);
            if ($plexmatch->getAction() === PlexmatchPlan::ACTION_KEEP && $plexmatch->getExisting() !== $plexmatch->getProposed() && $plexmatch->getProposed() !== null) {
                $warnings[] = new ReorganizationIssue(ReorganizationIssue::PLEXMATCH_DIFFERENT, sprintf(
                    'The series already has a .plexmatch with other content: it is kept (tick "replace" to write "%s").',
                    trim((string) $plexmatch->getProposed()),
                ));
            }
        }

        return new ReorganizationPlan($request, $current, $rows, $errors, $warnings, $this->fingerprint($request, $current, $rows, $errors, $warnings, $plexmatch), $plexmatch);
    }

    /**
     * The ".plexmatch" of the series folder: created when missing, replaced only when asked, never touched by
     * deletions (see the README, ".plexmatch").
     */
    private function plexmatchPlan(ReorganizationRequest $request, string $targetFolder): PlexmatchPlan
    {
        $seriesFolder = Path::getDirectory($targetFolder);
        if ($seriesFolder === '' || $seriesFolder === '/' || Path::isBasePath($this->tempFolder, $seriesFolder)) {
            return new PlexmatchPlan($seriesFolder === '' ? '/' : $seriesFolder, PlexmatchPlan::ACTION_UNAVAILABLE, null, null,
                'The season folder must be inside a series folder (e.g. /Show/Stagione 2): the .plexmatch goes there.');
        }

        $existing = $this->files->read($seriesFolder, PlexmatchPlan::FILE_NAME);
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
            (string) $download->getFolder(),
            $download->getFile(),
            $download->getEpisode(),
            $download->getEpisodes() ?? [],
            $download->getFile() === null ? ReorganizationRow::SOURCE_NO_FILE : ($this->files->exists((string) $download->getFolder(), $download->getFile()) ? ReorganizationRow::SOURCE_PRESENT : ReorganizationRow::SOURCE_MISSING),
        );
    }

    private function row(EpisodeDownload $download, string $targetFolder, int $offset): ReorganizationRow
    {
        $currentFolder = (string) $download->getFolder();
        // A record without folder has no file (it would be resolved against the library root)
        $currentFile = $download->getFolder() === null ? null : $download->getFile();

        // Target numbering, always from the provider originals
        try {
            $numbering = $this->calculator->compute($download->getOriginalEpisode(), $download->getOriginalFile(), $offset);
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
            $this->files->exists($currentFolder, $currentFile) => ReorganizationRow::SOURCE_PRESENT,
            $this->files->exists($currentFolder, $currentFile . '.part') => ReorganizationRow::SOURCE_PARTIAL,
            default => ReorganizationRow::SOURCE_MISSING,
        };

        $row = new ReorganizationRow($download, $targetFolder, $targetFile, $targetEpisode, $targetNumbers, $status);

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
                $stat = $this->files->stat($currentFolder, $sourceName);
                if ($stat !== null) {
                    $row->addFile(new ReorganizationFile($currentFolder, $sourceName, $targetFolder, $targetName, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']));
                }
            }
            $redownload = EpisodeDownloadManager::REDOWNLOAD_PREFIX . $download->getId() . '-' . $currentFile;
            if ($this->files->namesStartingWith($currentFolder, $currentFile . '.part-Frag') !== []
                || $this->files->namesStartingWith($currentFolder, $redownload . '.part-Frag') !== []) {
                $row->addError(ReorganizationIssue::FRAGMENTS, 'A half-downloaded fragmented file is next to it: retry the download first.');
            }
        }

        if ($status === ReorganizationRow::SOURCE_MISSING && $download->getState() === EpisodeDownloadState::completed) {
            $row->addWarning(ReorganizationIssue::SOURCE_MISSING, 'Completed, but the file is not on disk: only the record changes.');
        }

        $movesFiles = array_filter($row->getFiles(), static fn(ReorganizationFile $file) => $file->moves()) !== [];
        $row->setAction(match (true) {
            $movesFiles && $currentFolder !== $targetFolder && $currentFile !== $targetFile => ReorganizationAction::move_rename,
            $movesFiles && $currentFolder !== $targetFolder => ReorganizationAction::move,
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
     * Conflicts between the rows, the disk and the other downloads (blocking errors).
     *
     * @param list<ReorganizationRow> $rows
     * @param list<EpisodeDownload> $downloads the downloads of the plan
     */
    private function checkConflicts(array $rows, array $downloads): void
    {
        // Paths freed by the plan (files leaving them), and every path a file of the plan ends at
        $leaving = [];
        foreach ($rows as $row) {
            foreach ($row->getFiles() as $file) {
                if ($file->moves()) {
                    $leaving[$file->getSourceFolder() . "\0" . $file->getSourceName()] = true;
                }
            }
        }

        $targets = [];
        $sources = [];
        foreach ($rows as $row) {
            $download = $row->getDownload();

            // Two records on the same file (D9), in the plan or outside it (another series would point to nothing)
            if ($download->getFolder() !== null && $download->getFile() !== null) {
                $sources[$download->getFolder() . "\0" . $download->getFile()][] = $row;
                foreach ($this->downloadRepository->findByFolderAndFile($download->getFolder(), $download->getFile()) as $other) {
                    if (!in_array($other, $downloads, true) && !$other->getState()?->isRejected()) {
                        $row->addError(ReorganizationIssue::DUPLICATE_SOURCE, sprintf('Download #%d, of another anime, points to the same file: keep only one.', $other->getId()));
                    }
                }
            }

            $targetFile = $row->getTargetFile();
            if ($targetFile === null) {
                continue;
            }
            $targets[$row->getTargetFolder() . "\0" . $targetFile][] = $row;

            // Another record already uses the target name
            foreach ($this->downloadRepository->findByFolderAndFile($row->getTargetFolder(), $targetFile) as $owner) {
                if (!in_array($owner, $downloads, true) && !$owner->getState()?->isRejected()) {
                    $row->addError(ReorganizationIssue::TARGET_OWNED, sprintf('%s belongs to download #%d.', $targetFile, $owner->getId()));
                }
            }

            // Something already on disk at the target names that the plan does not move away
            $ownTargets = [];
            foreach ($row->getFiles() as $file) {
                $ownTargets[$file->getTargetName()] = $file;
            }
            if ($this->files->namesStartingWith($row->getTargetFolder(), $targetFile . '.part-Frag') !== []) {
                $row->addError(ReorganizationIssue::FOREIGN_PARTIAL, sprintf('Fragments of a half-downloaded %s are in %s.', $targetFile, $row->getTargetFolder()));
            }
            foreach ($this->companionNames($download->getId(), $download->getFile() ?? $targetFile, $targetFile) as [, $targetName]) {
                $key = $row->getTargetFolder() . "\0" . $targetName;
                $mine = isset($ownTargets[$targetName]) && !$ownTargets[$targetName]->moves();
                if ($mine || isset($leaving[$key]) || !$this->files->exists($row->getTargetFolder(), $targetName)) {
                    continue;
                }
                if ($targetName === $targetFile) {
                    $row->addError(ReorganizationIssue::TARGET_EXISTS, sprintf('%s/%s already exists on disk.', $row->getTargetFolder(), $targetName));
                } else {
                    $row->addError(ReorganizationIssue::FOREIGN_PARTIAL, sprintf('%s/%s, a partial file of another download, is in the way.', $row->getTargetFolder(), $targetName));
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
     * @return list<ReorganizationIssue>
     */
    private function folderErrors(ReorganizationKind $kind, string $folder): array
    {
        if (!$kind->isDelete()) {
            if (mb_strlen($folder) > 255) {
                return [new ReorganizationIssue(ReorganizationIssue::FOLDER_NOT_ALLOWED, 'The folder path is longer than 255 characters.')];
            }
            if ($folder === '/' || $folder === '') {
                return [new ReorganizationIssue(ReorganizationIssue::FOLDER_NOT_ALLOWED, 'The library root cannot be a season folder.')];
            }
            if (Path::isBasePath($this->tempFolder, $folder)) {
                return [new ReorganizationIssue(ReorganizationIssue::FOLDER_NOT_ALLOWED, sprintf('The temp folder %s (or a folder inside it) cannot be a season folder.', $this->tempFolder))];
            }
        }
        if (!$this->files->isDirectory($folder)) {
            return [new ReorganizationIssue(ReorganizationIssue::FOLDER_MISSING, sprintf('The folder %s does not exist: create it first.', $folder))];
        }

        return [];
    }

    /**
     * @return list<ReorganizationIssue>
     */
    private function sharedFolderWarnings(ReorganizationRequest $request, string $folder): array
    {
        $warnings = [];
        foreach ($this->seasonFolderRepository->findBy(['folder' => $folder]) as $other) {
            if ($other->getFolder() !== $folder || ($other->getTracker() === $request->getTracker() && $other->getId() === $request->getTrackerId())) {
                continue;
            }
            $warnings[] = new ReorganizationIssue(ReorganizationIssue::SHARED_FOLDER, sprintf(
                'The folder is also used by %s #%d (offset %d): check that the numbers do not overlap.',
                $other->getTracker(),
                $other->getId(),
                $other->getEpisodeOffset(),
            ));
        }

        return $warnings;
    }

    /**
     * Downloads whose folder, file or episode differ from what the current association gives.
     *
     * @param list<EpisodeDownload> $downloads
     */
    private function countMisaligned(array $downloads, SeasonFolder $association): int
    {
        $count = 0;
        foreach ($downloads as $download) {
            try {
                $numbering = $this->calculator->compute($download->getOriginalEpisode(), $download->getOriginalFile(), (int) $association->getEpisodeOffset());
            } catch (InvalidEpisodeNumberException) {
                $count++;
                continue;
            }
            $expectedFile = $download->getOriginalFile() === null ? $download->getFile() : $numbering->getFile();
            if ($download->getFolder() !== $association->getFolder() || $download->getFile() !== $expectedFile || $download->getEpisode() !== $numbering->getEpisode()) {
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
        foreach ($plan->getRows() as $row) {
            foreach ($row->getFiles() as $file) {
                if (!$file->moves()) {
                    continue;
                }
                $moves[] = [
                    'download_id' => $row->getDownload()->getId(),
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
        }

        $operation->setMoves($moves)
            ->setBefore($plan->getCurrent())
            ->setAfter($request->getKind()->isDelete() ? null : ['folder' => $this->normalizeFolder((string) $request->getFolder()), 'offset' => $request->getOffset()]);
        $this->entityManager->persist($operation);
        $this->entityManager->flush();

        $this->auditLogger->notice('Season folder operation #{id} prepared: {kind} {tracker}:{trackerId}', [
            'id' => $operation->getId(),
            'kind' => $request->getKind()->value,
            'tracker' => $request->getTracker(),
            'trackerId' => $request->getTrackerId(),
            'before' => $operation->getBefore(),
            'after' => $operation->getAfter(),
            'moves' => $moves,
        ]);

        return $operation;
    }

    /**
     * Sources to temporary names, then temporary names to targets. Never overwrites.
     *
     * @throws ReorganizationFileException
     */
    private function moveFiles(SeasonFolderOperation $operation): void
    {
        foreach ($operation->getMoves() as $move) {
            $this->files->move($move['source_folder'], $move['source_name'], $move['temp_folder'], $move['temp_name']);
        }
        foreach ($operation->getMoves() as $move) {
            $this->files->move($move['temp_folder'], $move['temp_name'], $move['target_folder'], $move['target_name']);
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
        if ($move !== null) {
            $this->files->sync($move['target_folder'], $move['target_name']);
        } elseif ($plexmatch?->writes()) {
            $this->files->sync($plexmatch->getFolder(), PlexmatchPlan::FILE_NAME);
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

        if ($plexmatch->getAction() === PlexmatchPlan::ACTION_CREATE) {
            $this->files->create($plexmatch->getFolder(), PlexmatchPlan::FILE_NAME, (string) $plexmatch->getProposed());
        } else {
            $this->files->replace($plexmatch->getFolder(), PlexmatchPlan::FILE_NAME, (string) $plexmatch->getProposed(), self::TEMP_PREFIX . $operation->getToken() . '-plexmatch');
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
                    ->setFolder($this->normalizeFolder((string) $request->getFolder()))
                    ->setEpisodeOffset((int) $request->getOffset())),
                ReorganizationKind::edit => $association
                    ?->setFolder($this->normalizeFolder((string) $request->getFolder()))
                    ->setEpisodeOffset((int) $request->getOffset()),
                ReorganizationKind::delete_keep, ReorganizationKind::delete_temp => $association !== null ? $this->entityManager->remove($association) : null,
            };

            $operation->setState(SeasonFolderOperationState::db_saved);
            $this->entityManager->flush();
        });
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
     */
    private function fingerprint(ReorganizationRequest $request, ?array $current, array $rows, array $errors, array $warnings, ?PlexmatchPlan $plexmatch = null): string
    {
        $data = [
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
        ];

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
