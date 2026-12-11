<?php

namespace App\AnimeBundle\Exception;

use RuntimeException;

/**
 * Thrown when a season offset would turn an episode number negative.
 */
class InvalidEpisodeNumberException extends RuntimeException
{
    public function __construct(string $originalEpisode, int $offset)
    {
        parent::__construct(sprintf(
            'Episode "%s" with offset %+d would have a negative number.',
            $originalEpisode,
            $offset
        ));
    }
}
