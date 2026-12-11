<?php

namespace App\AnimeBundle\Exception;

/**
 * A season folder operation was left half done: the library is blocked until its recovery runs.
 */
class AnimeLibraryRecoveryNeededException extends AnimeLibraryBusyException
{
    public function __construct(private readonly int $operationId)
    {
        parent::__construct(sprintf(
            'Season folder operation #%d was interrupted: run its recovery (Season folders page, or `bin/console anime:season-folders:recover`).',
            $operationId
        ));
    }

    public function getOperationId(): int
    {
        return $this->operationId;
    }
}
