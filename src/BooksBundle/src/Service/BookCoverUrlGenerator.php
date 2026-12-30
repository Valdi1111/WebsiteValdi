<?php

namespace App\BooksBundle\Service;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * URL of a cover thumbnail (LiipImagine, filter `books_thumb` or `books_cover`). The thumbnails are cached by book id,
 * so the cover version is appended: a cover that changed gets a new URL and the browser does not show its cached copy
 * of the old one.
 *
 * LiipImagine makes an image that is not there when the browser asks for it, and keeps a PHP process busy meanwhile: with
 * a page of new books the whole site waits. So there is no URL before CoverWarmup has made the image.
 */
class BookCoverUrlGenerator
{
    public function __construct(private readonly CacheManager $cacheManager)
    {
    }

    /**
     * @return string|null null for an image that is not made yet
     */
    public function url(int $bookId, ?string $coverVersion, string $filter): ?string
    {
        if (!$this->cacheManager->isStored((string) $bookId, $filter)) {
            return null;
        }
        $url = $this->cacheManager->getBrowserPath((string) $bookId, $filter);
        if ($coverVersion === null) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode($coverVersion);
    }
}
