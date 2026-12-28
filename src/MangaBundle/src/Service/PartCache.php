<?php

namespace App\MangaBundle\Service;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * What the site makes of the parts and keeps by their id: the covers and the sizes of the pages (PageSizeReader).
 * Nothing of it expires, so it is removed with its part, and made again when the part changes.
 */
class PartCache
{
    public function __construct(
        private readonly CacheManager           $cacheManager,
        #[Target('manga.page_sizes.cache')]
        private readonly CacheItemPoolInterface $pageSizes,
    ) {
    }

    /**
     * @param list<int> $ids of the parts
     */
    public function forget(array $ids): void
    {
        // Without a path the cache of the images removes every cover
        if ($ids === []) {
            return;
        }
        $keys = array_map(strval(...), $ids);
        $this->cacheManager->remove($keys, CoverUrlGenerator::FILTERS);
        $this->pageSizes->deleteItems($keys);
    }
}
