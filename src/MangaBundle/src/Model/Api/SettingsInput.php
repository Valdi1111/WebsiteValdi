<?php

namespace App\MangaBundle\Model\Api;

use App\MangaBundle\Model\LibraryContent;
use App\MangaBundle\Model\PlainNumber;
use App\MangaBundle\Model\ReadingDirection;
use App\MangaBundle\Model\ReadingMode;

/**
 * Body of PUT /api/libraries/{library}/settings.
 */
readonly class SettingsInput
{
    public function __construct(
        public LibraryContent   $content,
        public ReadingMode      $readingMode,
        public ReadingDirection $readingDirection,
        public PlainNumber      $plainNumber,
    ) {
    }
}
