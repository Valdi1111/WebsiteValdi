<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * A retry or a provider switch cannot be done on a download in its current state (the API answers 409).
 */
class DownloadActionException extends RuntimeException
{
}
