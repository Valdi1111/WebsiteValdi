<?php

namespace App\CoreBundle\Model\Activity;

/**
 * The sites with a panel of their operations (see src/CoreBundle/src/Service/Activity/README.md).
 */
enum ActivitySite: string
{
    case Anime = 'anime';
    case Books = 'books';
    case Manga = 'manga';
    case Videos = 'videos';

    /**
     * Who sees the operations: their errors have the names of the files.
     */
    public function adminRole(): string
    {
        return 'ROLE_ADMIN_' . strtoupper($this->value);
    }

    /**
     * The Mercure topic of the operations. An identifier for the hub only: it keeps the production host on dev too, and
     * assets/components/activity/activities.js repeats it.
     */
    public function topic(): string
    {
        return sprintf('https://%s.valdi.ovh/operations', $this->value);
    }
}
