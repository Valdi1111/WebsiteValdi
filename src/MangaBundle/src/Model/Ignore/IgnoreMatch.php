<?php

namespace App\MangaBundle\Model\Ignore;

/**
 * What ignores a file or a folder.
 */
final readonly class IgnoreMatch
{
    public function __construct(
        /** The .mangaignore, from the folder of the library */
        public string  $file,
        /** Its line, null when the file is empty */
        public ?string $rule,
    ) {
    }
}
