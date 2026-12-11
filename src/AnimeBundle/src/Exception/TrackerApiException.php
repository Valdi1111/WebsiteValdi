<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * A tracker API call failed (network, status, unexpected payload).
 */
class TrackerApiException extends RuntimeException
{
}
