<?php

namespace App\BooksBundle\Model;

use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A library as the pages see it (GET /api/libraries): never the entity, whose getters reach the disk and every shelf.
 * The folder on the server is in a group of its own, which only the answers to the books admins ask for.
 */
readonly class LibrarySummary
{
    /** What every reader gets */
    public const string GROUP = 'library:list';
    /** The folder too: only for ROLE_ADMIN_BOOKS */
    public const string ADMIN_GROUP = 'library:admin';

    public function __construct(
        #[Groups([self::GROUP])]
        public int    $id,
        #[Groups([self::GROUP])]
        public string $name,
        #[Groups([self::GROUP])]
        public int    $booksCount,
        #[Groups([self::GROUP])]
        public int    $shelvesCount,
        #[Groups([self::ADMIN_GROUP])]
        public string $basePath,
    ) {
    }
}
