<?php

namespace App\AnimeBundle\Model\Reorganization;

use App\AnimeBundle\Model\Library\Library;

/**
 * A season folder operation to preview or execute, for the association $tracker/$trackerId.
 */
readonly class ReorganizationRequest
{
    private bool $parts;

    /**
     * @param string|null $folder target folder (create and edit; ignored by deletes)
     * @param int|null $offset target episode offset (create and edit; ignored by deletes)
     * @param string|null $plexmatchTitle title to write in the series ".plexmatch" (null: write nothing)
     * @param bool $plexmatchReplace replace an existing ".plexmatch" with another title
     * @param Library $library the library of the target folder (create and edit; ignored by deletes)
     * @param bool $parts a film in parts (films library only: false in the series one)
     * @param list<string>|null $unownedFiles names of the files without record that move with the season (edit only);
     *        null: the ones that are of the anime
     */
    public function __construct(
        private ReorganizationKind $kind,
        private string             $tracker,
        private int                $trackerId,
        private ?string            $folder = null,
        private ?int               $offset = null,
        private ?string            $plexmatchTitle = null,
        private bool               $plexmatchReplace = false,
        private Library            $library = Library::series,
        bool                       $parts = false,
        private ?array             $unownedFiles = null,
    ) {
        $this->parts = $parts && $library === Library::films;
    }

    public function getPlexmatchTitle(): ?string
    {
        return $this->plexmatchTitle;
    }

    public function isPlexmatchReplace(): bool
    {
        return $this->plexmatchReplace;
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

    public function getLibrary(): Library
    {
        return $this->library;
    }

    public function isParts(): bool
    {
        return $this->parts;
    }

    /**
     * @return list<string>|null
     */
    public function getUnownedFiles(): ?array
    {
        return $this->unownedFiles;
    }

    /**
     * @return array{kind: string, tracker: string, tracker_id: int, library: string, folder: ?string, offset: ?int, parts: bool, plexmatch_title: ?string, plexmatch_replace: bool, unowned_files: list<string>|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'tracker' => $this->tracker,
            'tracker_id' => $this->trackerId,
            'library' => $this->library->value,
            'folder' => $this->folder,
            'offset' => $this->offset,
            'parts' => $this->parts,
            'plexmatch_title' => $this->plexmatchTitle,
            'plexmatch_replace' => $this->plexmatchReplace,
            'unowned_files' => $this->unownedFiles,
        ];
    }
}
