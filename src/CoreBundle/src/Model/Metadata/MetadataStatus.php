<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * Whether a series is still published, in the words of MangaBaka.
 */
enum MetadataStatus: string
{
    case Upcoming = 'upcoming';
    case Releasing = 'releasing';
    case Hiatus = 'hiatus';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    /** Only as the choice of an admin: from MangaBaka it is the same as nothing */
    case Unknown = 'unknown';
}
