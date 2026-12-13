<?php

namespace App\AnimeBundle\Model\Library;

use App\AnimeBundle\Entity\EpisodeDownload;

/**
 * One download of a Relink preview: where it points now, the file it would point to, and why.
 */
class RelinkPlanRow
{
    /** @var list<LibraryFixIssue> */
    public array $errors = [];
    /** @var list<LibraryFixIssue> */
    public array $warnings = [];
    /** @var list<array{library: Library, folder: string, file: string, size: int, mtime: int}> leftover pieces of its old download, deleted after the relink */
    public array $pieces = [];
    /** The integer offset whose computed name is exactly the target; null: a manual pick */
    public ?int $offset = null;
    /** @var array{dev: int, ino: int, size: int, mtime: int}|null the target file, null when it does not exist */
    public ?array $target = null;
    public ?LibraryFileStatus $fileStatus = null;

    public function __construct(
        public readonly int              $downloadId,
        public readonly ?EpisodeDownload $download,
        public readonly Library          $targetLibrary,
        public readonly string           $targetFolder,
        public readonly string           $targetFile,
    ) {
    }

    public function becomesCompleted(): bool
    {
        return $this->download !== null && $this->download->getState()?->value !== 'completed';
    }

    public function toArray(): array
    {
        $trigger = $this->download?->getTriggerTracker();

        return [
            'download_id' => $this->downloadId,
            'series_key' => $trigger !== null ? $trigger->getTracker() . ':' . $trigger->getTrackerId() : null,
            'state' => $this->download?->getState()?->value,
            'state_after' => $this->download !== null ? 'completed' : null,
            'library' => $this->download?->getLibrary()->value,
            'folder' => $this->download?->getFolder(),
            'file' => $this->download?->getFile(),
            'file_status' => $this->fileStatus?->value,
            'target_library' => $this->targetLibrary->value,
            'target_folder' => $this->targetFolder,
            'target_file' => $this->targetFile,
            'target_size' => $this->target['size'] ?? null,
            'target_mtime' => isset($this->target['mtime']) ? new \DateTimeImmutable('@' . $this->target['mtime'])->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DATE_ATOM) : null,
            'offset' => $this->offset,
            'pieces' => array_map(static fn(array $piece): array => ['library' => $piece['library']->value, 'folder' => $piece['folder'], 'file' => $piece['file'], 'size' => $piece['size']], $this->pieces),
            'errors' => LibraryFixIssue::listToArray($this->errors),
            'warnings' => LibraryFixIssue::listToArray($this->warnings),
        ];
    }
}
