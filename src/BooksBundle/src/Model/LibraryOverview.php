<?php

namespace App\BooksBundle\Model;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * What the "Manage libraries" drawer shows (GET /api/libraries/manage, books admins only).
 */
readonly class LibraryOverview
{
    /**
     * @param list<LibrarySummary> $libraries
     * @param list<int>            $unavailable  ids of the libraries whose folder is not there now (a disk not mounted)
     * @param list<string>         $roots        folders below which a library can be added; empty = adding is off
     * @param list<string>         $ignoredRoots entries of BOOKS_LIBRARY_ROOTS that are not used: relative paths and "/"
     * @param list<LibraryFolder>  $folders      the first level of the roots, without the folders of the libraries
     */
    public function __construct(
        #[Groups([LibrarySummary::ADMIN_GROUP])]
        public array $libraries,
        #[Groups([LibrarySummary::ADMIN_GROUP])]
        public array $unavailable,
        #[Groups([LibrarySummary::ADMIN_GROUP])]
        public array $roots,
        #[Groups([LibrarySummary::ADMIN_GROUP])]
        public array $ignoredRoots,
        #[Groups([LibrarySummary::ADMIN_GROUP])]
        public array $folders,
    ) {
    }
}
