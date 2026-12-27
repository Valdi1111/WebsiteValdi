<?php

namespace App\CoreBundle\Model\Library;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What the "Manage libraries" drawer shows (GET /api/libraries/manage, admins only).
 */
readonly class LibraryOverview
{
    /**
     * @param list<LibrarySummaryInterface> $libraries
     * @param list<int>                     $unavailable  ids of the libraries whose folder is not there now (a disk not mounted)
     * @param list<string>                  $roots        folders below which a library can be added; empty = adding is off
     * @param list<string>                  $ignoredRoots entries of the variable (LibraryRoots) that are not used: relative paths and "/"
     * @param list<LibraryFolder>           $folders      the first level of the roots, without the folders of the libraries
     */
    public function __construct(
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public array $libraries,
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public array $unavailable,
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public array $roots,
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public array $ignoredRoots,
        #[Groups([LibrarySummaryInterface::ADMIN_GROUP])]
        public array $folders,
    ) {
    }
}
