<?php

namespace App\BooksBundle\Service;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;

/**
 * URL of a cover thumbnail (LiipImagine, filter `books_thumb` or `books_cover`). The thumbnails are cached by book id,
 * so the cover version is appended: a cover that changed gets a new URL and the browser does not show its cached copy
 * of the old one.
 */
class BookCoverUrlGenerator
{
    public function __construct(private readonly CacheManager $cacheManager)
    {
    }

    public function url(int $bookId, ?string $coverVersion, string $filter): string
    {
        $url = $this->cacheManager->getBrowserPath((string) $bookId, $filter);
        if ($coverVersion === null) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode($coverVersion);
    }
}
