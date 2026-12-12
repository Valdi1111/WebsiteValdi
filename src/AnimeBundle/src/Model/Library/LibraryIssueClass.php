<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Classes of the problems the library check reports (see the "Library check" section of the bundle README).
 */
enum LibraryIssueClass: string
{
    /** The file is missing and files that can be it were found elsewhere */
    case moved = 'moved';
    /** Completed, the file is missing, no candidate, the folder exists */
    case file_missing = 'file_missing';
    /** Completed, the file is missing, no candidate, the folder does not exist */
    case folder_missing = 'folder_missing';
    /** Completed, but only pieces of a download are on disk */
    case partial = 'partial';
    /** The files are all present, but another season folder or offset explains them */
    case association_differs = 'association_differs';
    /** Folders and names match the season folder; only the episode numbers of the records are old */
    case records_stale = 'records_stale';
    /** The files are present, but no season folder and offset explains them all */
    case misaligned = 'misaligned';
    /** Two records point to the same file */
    case duplicate = 'duplicate';
    /** A file with no record sits at the name the reorganization would compute for the record */
    case blocking_file = 'blocking_file';
    /** Marked as removed: its file is gone on purpose (informative, not a problem) */
    case removed = 'removed';

    /**
     * Whether the class is a problem to fix; "removed" only informs.
     */
    public function isProblem(): bool
    {
        return $this !== self::removed;
    }
}
