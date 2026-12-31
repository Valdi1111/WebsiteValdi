<?php

namespace App\CoreBundle\Model\FileManager;

/**
 * What a search in a file manager found (FileSearcher), the best matches first.
 */
final readonly class FileSearchResult
{
    /**
     * @param list<array{folder: string, entry: \SplFileInfo, isFolder: bool}> $entries folder: the path of the folder an
     *                                                                                  entry is in, inside the root
     * @param int  $total      how many entries match, also the ones left out of $entries
     * @param bool $incomplete the time ended before every folder was read: there may be more
     * @param int  $missing    how many of the paths that were given are not there (FileSearcher::among())
     */
    public function __construct(
        public array $entries,
        public int $total,
        public bool $incomplete,
        public int $missing = 0,
    ) {
    }

    /**
     * Whether some of the entries found were left out, because they are too many.
     */
    public function isTruncated(): bool
    {
        return $this->total > count($this->entries);
    }
}
