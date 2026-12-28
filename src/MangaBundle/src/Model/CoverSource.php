<?php

namespace App\MangaBundle\Model;

/**
 * Where the cover of a series or of a part comes from.
 */
enum CoverSource: string
{
    /** The first page of the file: nothing is stored */
    case Page = 'page';
    /** An image of MangaBaka */
    case Provider = 'provider';
    /** An image an admin sent */
    case Upload = 'upload';
}
