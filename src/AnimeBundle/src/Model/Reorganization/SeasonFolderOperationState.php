<?php

namespace App\AnimeBundle\Model\Reorganization;

/**
 * Journal state of a season folder operation.
 */
enum SeasonFolderOperationState: string
{
    /** Journal written; files may be anywhere between source, temporary and target names. Recovery undoes it. */
    case prepared = 'prepared';

    /** Records saved (in the same transaction); files may still be on temporary names. Recovery completes it. */
    case db_saved = 'db_saved';

    /** Finished */
    case done = 'done';

    /** Undone: every file is back at its source */
    case rolled_back = 'rolled_back';

    /**
     * Given up by hand (`anime:season-folders:recover --abandon`) after the recovery reported problems it cannot
     * solve: the library is unblocked, the files are wherever the last recovery left them
     */
    case abandoned = 'abandoned';

    public function isPending(): bool
    {
        return $this === self::prepared || $this === self::db_saved;
    }
}
