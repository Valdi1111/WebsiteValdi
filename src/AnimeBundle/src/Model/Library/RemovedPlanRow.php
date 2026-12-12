<?php

namespace App\AnimeBundle\Model\Library;

use App\AnimeBundle\Entity\EpisodeDownload;

/**
 * One download of a removed mark preview (mark, unmark, redownload): whether the action applies to it, and why not.
 */
class RemovedPlanRow
{
    /** Why the action does not apply, null when it does */
    public ?string $reason = null;
    /** @var list<LibraryFixIssue> */
    public array $warnings = [];
    public ?LibraryFileStatus $fileStatus = null;

    public function __construct(
        public readonly int              $downloadId,
        public readonly ?EpisodeDownload $download,
    ) {
    }

    public function isEligible(): bool
    {
        return $this->download !== null && $this->reason === null;
    }

    public function toArray(): array
    {
        $trigger = $this->download?->getTriggerTracker();

        return [
            'download_id' => $this->downloadId,
            'series_key' => $trigger !== null ? $trigger->getTracker() . ':' . $trigger->getTrackerId() : null,
            'state' => $this->download?->getState()?->value,
            'library' => $this->download?->getLibrary()->value,
            'folder' => $this->download?->getFolder(),
            'file' => $this->download?->getFile(),
            'file_status' => $this->fileStatus?->value,
            'removed_at' => $this->download?->getRemovedAt()?->format(\DATE_ATOM),
            'eligible' => $this->isEligible(),
            'reason' => $this->reason,
            'warnings' => LibraryFixIssue::listToArray($this->warnings),
        ];
    }
}
