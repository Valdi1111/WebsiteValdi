<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * Where the cover of a series or of a part comes from.
 */
enum CoverSource: string
{
    /** The automatic one, from the files: nothing is stored */
    case Page = 'page';
    /** An image of MangaBaka */
    case Provider = 'provider';
    /** An image an admin sent */
    case Upload = 'upload';
}
