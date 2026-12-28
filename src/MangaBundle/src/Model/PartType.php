<?php

namespace App\MangaBundle\Model;

/**
 * How a part is on the disk.
 */
enum PartType: string
{
    /** A .cbz, .zip or .cbr file with one image per page */
    case Archive = 'archive';
    /** A folder with one image per page */
    case Folder = 'folder';

    /**
     * The path of a part without its extension: what stays when only the format changes ("Chapter 1", "Chapter 1.cbz").
     */
    public function stem(string $path): string
    {
        return $this === self::Folder ? $path : (string) preg_replace('/\.[^.\/]*$/', '', $path);
    }
}
