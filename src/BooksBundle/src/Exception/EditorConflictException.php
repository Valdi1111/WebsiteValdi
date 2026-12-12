<?php

namespace App\BooksBundle\Exception;

/**
 * The request was made against an older state:
 * - REASON_ETAG: the file changed since the editor loaded it (another tab saved it);
 * - REASON_SOURCE: the .epub changed on disk since it was extracted or last saved (e.g. replaced through the file
 *   manager); a Save can overwrite it on purpose.
 */
class EditorConflictException extends EditorException
{
    public const string REASON_ETAG = 'etag_mismatch';
    public const string REASON_SOURCE = 'source_changed';

    public function __construct(private readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
