<?php

namespace App\BooksBundle\Model;

use App\CoreBundle\Model\Library\LibrarySummaryInterface;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A library as the pages see it (GET /api/libraries): never the entity, whose getters reach the disk and every shelf.
 */
readonly class LibrarySummary implements LibrarySummaryInterface
{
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
