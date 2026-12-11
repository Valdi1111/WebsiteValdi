<?php

namespace App\AnimeBundle\Model\Library;

/**
 * A name found in a library folder (not a directory).
 */
readonly class LibraryEntry
{
    public function __construct(
        /** A symbolic link: never a candidate, but it counts as a present file for the record that points to it */
        public bool $link,
        public int  $size,
        public int  $mtime,
    ) {
    }
}
