<?php

namespace App\AnimeBundle\Model\Reorganization;

use App\AnimeBundle\Model\Library\Library;

/**
 * One file on disk of a download (the episode, or a ".part"/".ytdl"/".redownload-…" file of it) and the name it
 * gets. Device and inode identify it during the operation and its recovery. Source and target may be in different
 * libraries (a film moving from the temp folder of the series library to the films library).
 */
readonly class ReorganizationFile
{
    public function __construct(
        private Library $sourceLibrary,
        private string $sourceFolder,
        private string $sourceName,
        private Library $targetLibrary,
        private string $targetFolder,
        private string $targetName,
        private int    $dev,
        private int    $ino,
        private int    $size,
        private int    $mtime,
    ) {
    }

    public function getSourceLibrary(): Library
    {
        return $this->sourceLibrary;
    }

    public function getTargetLibrary(): Library
    {
        return $this->targetLibrary;
    }

    public function getSourceFolder(): string
    {
        return $this->sourceFolder;
    }

    public function getSourceName(): string
    {
        return $this->sourceName;
    }

    public function getTargetFolder(): string
    {
        return $this->targetFolder;
    }

    public function getTargetName(): string
    {
        return $this->targetName;
    }

    public function getDev(): int
    {
        return $this->dev;
    }

    public function getIno(): int
    {
        return $this->ino;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getMtime(): int
    {
        return $this->mtime;
    }

    public function moves(): bool
    {
        return $this->sourceLibrary !== $this->targetLibrary || $this->sourceFolder !== $this->targetFolder || $this->sourceName !== $this->targetName;
    }

    /**
     * Whether it moves from one library to the other (only possible when they are on one filesystem).
     */
    public function crossesLibraries(): bool
    {
        return $this->sourceLibrary !== $this->targetLibrary;
    }

    /**
     * @return array{source_library: string, source_folder: string, source_name: string, target_library: string, target_folder: string, target_name: string, size: int}
     */
    public function toArray(): array
    {
        return [
            'source_library' => $this->sourceLibrary->value,
            'source_folder' => $this->sourceFolder,
            'source_name' => $this->sourceName,
            'target_library' => $this->targetLibrary->value,
            'target_folder' => $this->targetFolder,
            'target_name' => $this->targetName,
            'size' => $this->size,
        ];
    }
}
