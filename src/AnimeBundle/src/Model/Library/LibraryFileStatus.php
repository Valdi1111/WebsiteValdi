<?php

namespace App\AnimeBundle\Model\Library;

/**
 * Where the file of a download is, as the library check sees it.
 */
enum LibraryFileStatus: string
{
    /** The file is at its folder and name */
    case present = 'present';
    /** Only pieces of a download are there (".part", ".ytdl", ".part-Frag*", a redownload's temporary file) */
    case partial = 'partial';
    /** Nothing is there */
    case missing = 'missing';
    /** The library cannot be read (disk not mounted): nothing can be said */
    case unknown = 'unknown';
}
