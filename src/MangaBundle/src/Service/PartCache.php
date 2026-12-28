<?php

namespace App\MangaBundle\Service;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * What the site keeps of the parts and of the series outside the database. Nothing of it expires.
 *
 * - What it makes of the file of a part: the cover from the first page, and the sizes of the pages (PageSizeReader).
 *   forget() removes it when the file changes, and it is made again.
 * - The covers that MangaBaka gave or an admin sent (CoverStore). Nothing makes them again: only remove() and
 *   removeSeries() take them away, when the part or the series is deleted.
 */
class PartCache
{
    public function __construct(
        private readonly CacheManager           $cacheManager,
        #[Target('manga.page_sizes.cache')]
        private readonly CacheItemPoolInterface $pageSizes,
        private readonly CoverStore             $covers,
    ) {
    }

    /**
     * The files of these parts changed.
     *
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

    /**
     * These parts are deleted.
     *
     * @param list<int> $ids of the parts
     */
    public function remove(array $ids): void
    {
        $this->forget($ids);
        foreach ($ids as $id) {
            $this->covers->clean('parts/' . $id);
        }
    }

    /**
     * These series are deleted. Their parts need remove().
     *
     * @param list<int> $ids of the series
     */
    public function removeSeries(array $ids): void
    {
        foreach ($ids as $id) {
            $this->covers->clean('series/' . $id);
        }
    }
}
