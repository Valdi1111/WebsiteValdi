<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Content of the libraries read in one walk: for each library and folder (relative to the library root,
 * "/Show/Stagione 1"), its names.
 */
readonly class LibraryListing
{
    /**
     * @param array<string, array<string, array<string, LibraryEntry>>> $libraries library value => folder => name => entry (directories excluded)
     */
    public function __construct(
        private array $libraries,
    ) {
    }

    public function hasFolder(Library $library, string $folder): bool
    {
        return isset($this->libraries[$library->value][$folder]);
    }

    /**
     * @return array<string, LibraryEntry>|null null when the folder does not exist
     */
    public function entries(Library $library, string $folder): ?array
    {
        return $this->libraries[$library->value][$folder] ?? null;
    }

    /**
     * The folders of one library (empty when it was not read).
     *
     * @return array<string, array<string, LibraryEntry>>
     */
    public function folders(Library $library): array
    {
        return $this->libraries[$library->value] ?? [];
    }

    /**
     * The libraries that were read.
     *
     * @return list<Library>
     */
    public function libraries(): array
    {
        return array_map(Library::from(...), array_map('strval', array_keys($this->libraries)));
    }

    public function folderCount(): int
    {
        return array_sum(array_map('count', $this->libraries));
    }

    public function fileCount(): int
    {
        $count = 0;
        foreach ($this->libraries as $folders) {
            $count += array_sum(array_map('count', $folders));
        }

        return $count;
    }
}
