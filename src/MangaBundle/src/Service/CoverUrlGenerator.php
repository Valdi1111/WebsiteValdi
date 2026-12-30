<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\PartMetadata;
use App\MangaBundle\Entity\SeriesMetadata;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * URL of a cover (LiipImagine). It changes with the image, so the browser never shows its cached copy of the old one:
 *
 * - The first page of a part is cached by the id of the part, and its size and its time are appended.
 * - The path of a stored cover (CoverStore) has its version.
 *
 * LiipImagine makes an image that is not there when the browser asks for it, and keeps a PHP process busy meanwhile. A
 * page can show hundreds of thumbnails of first pages, so there is no URL before CoverWarmup has made them. The large
 * cover is one for each page of a series.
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
     * The first page of a part. Null for a part that cannot be read, and for a thumbnail that is not made yet.
     */
    public function url(Part $part, string $filter): ?string
    {
        $path = (string) $part->getId();
        if ($part->getError() !== null || ($filter === self::FILTER_THUMB && !$this->cacheManager->isStored($path, $filter))) {
            return null;
        }
        $url = $this->cacheManager->getBrowserPath($path, $filter);

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . dechex($part->getModified()) . '-' . dechex($part->getSize());
    }

    /**
     * The cover that is stored for a series or a part, null without one.
     */
    public function stored(SeriesMetadata|PartMetadata|null $metadata, string $filter): ?string
    {
        $path = $metadata?->getCoverPath();

        return $path === null ? null : $this->cacheManager->getBrowserPath($path, $filter);
    }
}
