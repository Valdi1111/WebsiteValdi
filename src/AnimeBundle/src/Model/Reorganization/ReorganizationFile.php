<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * One file on disk of a download (the episode, or a ".part"/".ytdl"/".redownload-…" file of it) and the name it
 * gets. Device and inode identify it during the operation and its recovery.
 */
readonly class ReorganizationFile
{
    public function __construct(
        private string $sourceFolder,
        private string $sourceName,
        private string $targetFolder,
        private string $targetName,
        private int    $dev,
        private int    $ino,
        private int    $size,
        private int    $mtime,
    ) {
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
        return $this->sourceFolder !== $this->targetFolder || $this->sourceName !== $this->targetName;
    }

    /**
     * @return array{source_folder: string, source_name: string, target_folder: string, target_name: string, size: int}
     */
    public function toArray(): array
    {
        return [
            'source_folder' => $this->sourceFolder,
            'source_name' => $this->sourceName,
            'target_folder' => $this->targetFolder,
            'target_name' => $this->targetName,
            'size' => $this->size,
        ];
    }
}
