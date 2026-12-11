<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * A season folder operation to preview or execute, for the association $tracker/$trackerId.
 */
readonly class ReorganizationRequest
{
    /**
     * @param string|null $folder target folder (create and edit; ignored by deletes)
     * @param int|null $offset target episode offset (create and edit; ignored by deletes)
     */
    public function __construct(
        private ReorganizationKind $kind,
        private string             $tracker,
        private int                $trackerId,
        private ?string            $folder = null,
        private ?int               $offset = null,
    ) {
    }

    public function getKind(): ReorganizationKind
    {
        return $this->kind;
    }

    public function getTracker(): string
    {
        return $this->tracker;
    }

    public function getTrackerId(): int
    {
        return $this->trackerId;
    }

    public function getFolder(): ?string
    {
        return $this->folder;
    }

    public function getOffset(): ?int
    {
        return $this->offset;
    }

    /**
     * @return array{kind: string, tracker: string, tracker_id: int, folder: ?string, offset: ?int}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'tracker' => $this->tracker,
            'tracker_id' => $this->trackerId,
            'folder' => $this->folder,
            'offset' => $this->offset,
        ];
    }
}
