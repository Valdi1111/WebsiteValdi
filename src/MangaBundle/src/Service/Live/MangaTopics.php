<?php

namespace App\MangaBundle\Service\Live;

/**
 * Mercure topics of the manga site (see the bundle README, "Live updates"). Identifiers for the hub only: they keep the
 * production host on dev too, and assets/components/live/liveTopics.js repeats them.
 */
final class MangaTopics
{
    /** What changed on the pages, for every reader (ROLE_USER_MANGA) */
    public const string CHANGES = 'https://manga.valdi.ovh/changes';
}
