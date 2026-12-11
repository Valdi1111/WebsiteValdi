<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * The anime library guard stayed busy (another operation on the library is running): retry shortly.
 */
class AnimeLibraryBusyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Another operation on the anime library is running, retry in a few seconds.');
    }
}
