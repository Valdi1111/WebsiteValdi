<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * A retry, a provider switch, a cancellation or a deletion cannot be done on a download in its current state (the API
 * answers 409).
 */
class DownloadActionException extends RuntimeException
{
}
