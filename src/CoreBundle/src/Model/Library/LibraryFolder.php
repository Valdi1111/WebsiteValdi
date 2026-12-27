<?php

namespace App\CoreBundle\Model\Library;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A folder of the server offered to the admins while they choose the one of a new library.
 */
readonly class LibraryFolder
{
    public function __construct(
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public string $path,
        /** There is already a library somewhere below it: it cannot become one, but another folder in it can */
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public bool   $containsLibrary,
    ) {
    }
}
