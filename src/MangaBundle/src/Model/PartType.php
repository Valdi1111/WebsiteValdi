<?php

namespace App\MangaBundle\Model;

/**
 * How a part is on the disk.
 */
enum PartType: string
{
    /** A .cbz or .zip file with one image per page */
    case Archive = 'archive';
    /** A folder with one image per page */
    case Folder = 'folder';
}
