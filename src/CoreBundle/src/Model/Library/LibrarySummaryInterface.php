<?php

namespace App\CoreBundle\Model\Library;

/**
 * A library as the pages see it (GET /api/libraries), to which each site adds what it counts. The folder on the server
 * belongs to a group of its own, which only the answers to the admins ask for.
 */
interface LibrarySummaryInterface
{
    /** What every user of the site gets */
    public const string GROUP = 'library:list';
    /** The folder too: only for the admins of the site */
    public const string ADMIN_GROUP = 'library:admin';

    public int $id { get; }

    public string $name { get; }

    public string $basePath { get; }
}
