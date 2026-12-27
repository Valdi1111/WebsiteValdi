<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * URL of the cover of a part (LiipImagine). The images are cached by the id of the part, so its size and its time are
 * appended: a file that changed gets a new URL and the browser does not show its cached copy of the old cover.
 */
class CoverUrlGenerator
{
    public const string FILTER_THUMB = 'manga_thumb';
    public const string FILTER_COVER = 'manga_cover';
    public const array FILTERS = [self::FILTER_THUMB, self::FILTER_COVER];

    public function __construct(private readonly CacheManager $cacheManager)
    {
    }

    /**
     * Null for a part that cannot be read.
     */
    public function url(Part $part, string $filter): ?string
    {
        if ($part->getError() !== null) {
            return null;
        }
        $url = $this->cacheManager->getBrowserPath((string) $part->getId(), $filter);

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . dechex($part->getModified()) . '-' . dechex($part->getSize());
    }
}
