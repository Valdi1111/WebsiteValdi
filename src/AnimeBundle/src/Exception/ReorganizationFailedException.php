<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * A season folder operation failed while running. The message says whether it was undone or is waiting for the
 * recovery.
 */
class ReorganizationFailedException extends RuntimeException
{
}
