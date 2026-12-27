<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Pages\PartPages;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The width and the height of the pages of a part, for the reader: it keeps the place of a page that is not loaded yet,
 * and chooses the vertical mode. Only the start of each image is read, once, then the sizes are in the cache.
 */
class PageSizeReader
{
    private const int TTL = 90 * 86400;
    private const int HEAD_BYTES = 64 * 1024;
    /** For a JPEG with long metadata before its size */
    private const int LONG_HEAD_BYTES = 1024 * 1024;

    public function __construct(
        #[Target('manga.page_sizes.cache')]
        private readonly CacheItemPoolInterface $cache,
        /** Seconds: a slow disk must not hold the reader. The next request reads the pages that are left */
        private readonly float                  $maxTime = 1.0,
    ) {
    }

    /**
     * @return list<array{width: ?int, height: ?int}> null when it is not known, or not known yet
     */
    public function read(Part $part, PartPages $pages): array
    {
        $item = $this->cache->getItem((string) $part->getId());
        ['version' => $version, 'sizes' => $sizes] = $item->get() ?? ['version' => null, 'sizes' => []];
        if ($version !== $pages->getVersion()) {
            $sizes = [];
        }

        $known = count($sizes);
        $end = microtime(true) + $this->maxTime;
        for ($page = $known + 1; $page <= $pages->count() && microtime(true) < $end; ++$page) {
            $sizes[] = $this->readPage($pages, $page);
        }
        if (count($sizes) > $known) {
            $this->cache->save($item->set(['version' => $pages->getVersion(), 'sizes' => $sizes])->expiresAfter(self::TTL));
        }

        return array_map(
            static fn (?array $size): array => ['width' => $size[0] ?? null, 'height' => $size[1] ?? null],
            array_pad($sizes, $pages->count(), null),
        );
    }

    /**
     * @return array{int, int}|null
     */
    private function readPage(PartPages $pages, int $page): ?array
    {
        try {
            $stream = $pages->open($page);
        } catch (MangaException) {
            return null;
        }
        $head = (string) stream_get_contents($stream, self::HEAD_BYTES);
        $size = @getimagesizefromstring($head);
        if ($size === false && strlen($head) === self::HEAD_BYTES) {
            $size = @getimagesizefromstring($head . stream_get_contents($stream, self::LONG_HEAD_BYTES));
        }
        fclose($stream);

        return $size !== false && $size[0] > 0 && $size[1] > 0 ? [$size[0], $size[1]] : null;
    }
}
