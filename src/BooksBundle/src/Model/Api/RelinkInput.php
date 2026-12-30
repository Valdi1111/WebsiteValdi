<?php

namespace App\BooksBundle\Model\Api;

/**
 * Body of POST /api/libraries/{library}/books/{book}/relink and /shelves/{shelf}/relink.
 */
readonly class RelinkInput
{
    public function __construct(
        /**
         * The `id` of the chosen candidate. For a book: the id of another book, whose file it is now, or the path of a file
         * that is not registered. For a shelf: the path of a folder
         */
        public int|string $target,
    ) {
    }
}
