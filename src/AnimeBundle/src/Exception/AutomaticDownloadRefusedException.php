<?php

namespace App\AnimeBundle\Exception;

use App\AnimeBundle\Model\ListAnimeStatus;

/**
 * An automatic download of an anime that is in a cached list, but not in the one of the main tracker or not with one of
 * the statuses chosen in the Settings page.
 */
class AutomaticDownloadRefusedException extends \RuntimeException
{
    /**
     * @param ListAnimeStatus|null $status null when the anime is not in the list of $tracker
     */
    public function __construct(string $tracker, ?ListAnimeStatus $status)
    {
        parent::__construct($status === null
            ? sprintf('Not downloaded automatically: this series is not in the list of the main tracker (%s).', $tracker)
            : sprintf('Not downloaded automatically: this series has the status "%s" in the list of the main tracker (%s).', $status->value, $tracker));
    }
}
