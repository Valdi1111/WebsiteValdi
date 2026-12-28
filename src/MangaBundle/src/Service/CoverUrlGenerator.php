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
     * The first page of a part. Null for a part that cannot be read.
     */
    public function url(Part $part, string $filter): ?string
    {
        if ($part->getError() !== null) {
            return null;
        }
        $url = $this->cacheManager->getBrowserPath((string) $part->getId(), $filter);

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
