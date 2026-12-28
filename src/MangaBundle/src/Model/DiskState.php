<?php

namespace App\MangaBundle\Model;

/**
 * Whether a series or a part is on the disk, as the last scan found it.
 */
enum DiskState: string
{
    case Present = 'present';
    /** Not found. The row stays, with the progress of the users, for when it comes back */
    case Missing = 'missing';
    /** On the disk, but a rule of a .mangaignore covers it (IgnoreFile) */
    case Ignored = 'ignored';
}
