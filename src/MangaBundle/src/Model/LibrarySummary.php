<?php

namespace App\MangaBundle\Model;

use App\CoreBundle\Model\Library\LibrarySummaryInterface;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * A library as the pages see it (GET /api/libraries).
 */
readonly class LibrarySummary implements LibrarySummaryInterface
{
    /**
     * @param int $seriesCount without the missing ones
     */
    public function __construct(
        #[Groups([self::GROUP])]
        public int    $id,
        #[Groups([self::GROUP])]
        public string $name,
        #[Groups([self::GROUP])]
        public int    $seriesCount,
        #[Groups([self::ADMIN_GROUP])]
        public string $basePath,
    ) {
    }
}
