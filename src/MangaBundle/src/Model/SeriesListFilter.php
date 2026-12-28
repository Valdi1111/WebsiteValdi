<?php

namespace App\MangaBundle\Model;

/**
 * Filters of the list of series (GET /api/libraries/{library}/series?filter=). The first three share out the series that
 * are on the disk.
 */
enum SeriesListFilter: string
{
    /** Nothing was read */
    case Unread = 'unread';
    /** Begun, with a part that is not finished */
    case Reading = 'reading';
    /** Every part is finished */
    case Read = 'read';
    /** Gone from the disk, or with a part that is */
    case Missing = 'missing';
}
