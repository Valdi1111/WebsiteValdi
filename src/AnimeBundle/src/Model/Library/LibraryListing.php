<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Content of the library read in one walk: for each folder (relative to the library, "/Show/Stagione 1"), its names.
 */
readonly class LibraryListing
{
    /**
     * @param array<string, array<string, LibraryEntry>> $folders folder => name => entry (directories excluded)
     */
    public function __construct(
        private array $folders,
    ) {
    }

    public function hasFolder(string $folder): bool
    {
        return isset($this->folders[$folder]);
    }

    /**
     * @return array<string, LibraryEntry>|null null when the folder does not exist
     */
    public function entries(string $folder): ?array
    {
        return $this->folders[$folder] ?? null;
    }

    /**
     * @return array<string, array<string, LibraryEntry>>
     */
    public function folders(): array
    {
        return $this->folders;
    }

    public function folderCount(): int
    {
        return count($this->folders);
    }

    public function fileCount(): int
    {
        return array_sum(array_map('count', $this->folders));
    }
}
