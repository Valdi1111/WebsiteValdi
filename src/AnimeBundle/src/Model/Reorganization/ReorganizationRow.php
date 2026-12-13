<?php

namespace App\AnimeBundle\Model\Reorganization;

use App\AnimeBundle\Entity\EpisodeDownload;
use App\AnimeBundle\Model\Library\Library;

/**
 * One download of a season folder operation: where it is, where it goes, what happens, and its problems.
 * Built by SeasonFolderReorganizer::plan().
 */
class ReorganizationRow
{
    /** Files on disk only partially downloaded or not at all */
    public const string SOURCE_PRESENT = 'present';
    public const string SOURCE_PARTIAL = 'partial';
    public const string SOURCE_MISSING = 'missing';
    public const string SOURCE_NO_FILE = 'no_file';
    public const string SOURCE_RUNNING = 'running';

    private ReorganizationAction $action = ReorganizationAction::none;

    /** @var list<ReorganizationFile> */
    private array $files = [];

    /** @var list<ReorganizationIssue> */
    private array $errors = [];

    /** @var list<ReorganizationIssue> */
    private array $warnings = [];

    /** Values of the record when the plan was made (the record itself changes when the plan is executed) */
    private readonly Library $currentLibrary;
    private readonly ?string $currentFolder;
    private readonly ?string $currentFile;
    private readonly ?string $currentEpisode;
    /** @var list<int|float> */
    private readonly array $currentNumbers;

    /**
     * @param list<int|float> $targetNumbers
     */
    public function __construct(
        private readonly EpisodeDownload $download,
        private readonly Library         $targetLibrary,
        private readonly string          $targetFolder,
        private readonly ?string         $targetFile,
        private readonly ?string         $targetEpisode,
        private readonly array           $targetNumbers,
        private readonly string          $sourceStatus,
    ) {
        $this->currentLibrary = $download->getLibrary();
        $this->currentFolder = $download->getFolder();
        $this->currentFile = $download->getFile();
        $this->currentEpisode = $download->getEpisode();
        $this->currentNumbers = array_values($download->getEpisodes() ?? []);
    }

    public function getDownload(): EpisodeDownload
    {
        return $this->download;
    }

    public function getCurrentLibrary(): Library
    {
        return $this->currentLibrary;
    }

    public function getTargetLibrary(): Library
    {
        return $this->targetLibrary;
    }

    public function getTargetFolder(): string
    {
        return $this->targetFolder;
    }

    public function getTargetFile(): ?string
    {
        return $this->targetFile;
    }

    public function getTargetEpisode(): ?string
    {
        return $this->targetEpisode;
    }

    /**
     * @return list<int|float>
     */
    public function getTargetNumbers(): array
    {
        return $this->targetNumbers;
    }

    public function getSourceStatus(): string
    {
        return $this->sourceStatus;
    }

    public function getAction(): ReorganizationAction
    {
        return $this->action;
    }

    public function setAction(ReorganizationAction $action): void
    {
        $this->action = $action;
    }

    /**
     * @return list<ReorganizationFile>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    public function addFile(ReorganizationFile $file): void
    {
        $this->files[] = $file;
    }

    /**
     * Whether the record changes (library, folder, file name or episode numbers).
     */
    public function changesRecord(): bool
    {
        return $this->currentLibrary !== $this->targetLibrary
            || $this->currentFolder !== $this->targetFolder
            || $this->currentFile !== $this->targetFile
            || $this->currentEpisode !== $this->targetEpisode
            || $this->currentNumbers != $this->targetNumbers;
    }

    /**
     * @return list<ReorganizationIssue>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    public function addError(string $code, string $message): void
    {
        $this->errors[] = new ReorganizationIssue($code, $message);
    }

    /**
     * @return list<ReorganizationIssue>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function addWarning(string $code, string $message): void
    {
        $this->warnings[] = new ReorganizationIssue($code, $message);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $download = $this->download;

        return [
            'download_id' => $download->getId(),
            'state' => $download->getState()?->value,
            'provider' => $download->getProvider(),
            'original_episode' => $download->getOriginalEpisode(),
            'current_episode' => $this->currentEpisode,
            'target_episode' => $this->targetEpisode,
            'current_library' => $this->currentLibrary->value,
            'current_folder' => $this->currentFolder,
            'current_file' => $this->currentFile,
            'target_library' => $this->targetLibrary->value,
            'target_folder' => $this->targetFolder,
            'target_file' => $this->targetFile,
            'source_status' => $this->sourceStatus,
            'action' => $this->action->value,
            'files' => array_map(static fn(ReorganizationFile $file) => $file->toArray(), $this->files),
            'errors' => array_map(static fn(ReorganizationIssue $issue) => $issue->toArray(), $this->errors),
            'warnings' => array_map(static fn(ReorganizationIssue $issue) => $issue->toArray(), $this->warnings),
        ];
    }
}
