<?php

namespace App\AnimeBundle\Service\Live;

/**
 * Mercure topics of the live downloads (see the bundle README, "Live downloads"). Identifiers for the hub only: they
 * keep the production host on dev too, and assets/components/downloads/live/liveTopics.js repeats them.
 */
final class AnimeTopics
{
    /** Changes of downloads and their progress: for the readers of the downloads (ROLE_USER_ANIME) */
    public const string DOWNLOADS = 'https://anime.valdi.ovh/downloads';

    /** Downloads that gave up (no automatic retry left): for the admins (ROLE_ADMIN_ANIME) */
    public const string DOWNLOAD_FAILURES = 'https://anime.valdi.ovh/downloads/failures';
}
