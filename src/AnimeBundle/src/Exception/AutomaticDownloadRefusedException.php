<?php

namespace App\AnimeBundle\Exception;

use App\AnimeBundle\Model\ListAnimeStatus;

/**
 * An automatic download that the choices of the Settings page leave out: the anime is not in the list of the main tracker
 * or has another status, or the provider is not the main one.
 */
class AutomaticDownloadRefusedException extends \RuntimeException
{
    /**
     * @param ListAnimeStatus|null $status null when the anime is not in the list of $tracker
     */
    public static function status(string $tracker, ?ListAnimeStatus $status): self
    {
        return new self($status === null
            ? sprintf('Not downloaded automatically: this series is not in the list of the main tracker (%s).', $tracker)
            : sprintf('Not downloaded automatically: this series has the status "%s" in the list of the main tracker (%s).', $status->value, $tracker));
    }

    public static function provider(string $provider, string $mainProvider): self
    {
        return new self(sprintf('Not downloaded automatically: %s is not the main provider (%s).', $provider, $mainProvider));
    }
}
