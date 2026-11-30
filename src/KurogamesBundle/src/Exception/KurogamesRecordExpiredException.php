<?php

namespace App\KurogamesBundle\Exception;

/**
 * The convene record API answered "code -1": the record id of the history URL has expired (the same code also
 * covers generic failures of that API). The user must open the convene history in game again.
 */
class KurogamesRecordExpiredException extends KurogamesException
{
    public const int CODE_RECORD_EXPIRED = -1;

    public function __construct(string $message = 'The convene history link has expired. Open the convene history in game and import the new link.')
    {
        parent::__construct($message, self::CODE_RECORD_EXPIRED);
    }
}
