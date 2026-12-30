<?php

namespace App\CoreBundle\Service\Metadata;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The covers that are not made from the files of a site: the ones of MangaBaka and the ones an admin sent. They are in a
 * folder of the site, as "series/5/{version}" (MetadataFieldsTrait::getCoverPath()). LiipImagine makes the images of the
 * pages from them, under the same path.
 *
 * Each site has its own service, a class that extends this one and gives it its folder and its filters.
 */
abstract class CoverStore
{
    private const string PATH = '~^[a-z]+/\d+/[0-9a-f]{16}$~';

    private readonly Filesystem $filesystem;

    /**
     * @param list<string> $filters the ones of LiipImagine that the site makes its covers with. Without them the images
     *                              of the other sites with the same path would be removed too
     */
    public function __construct(
        private readonly string       $folder,
        private readonly array        $filters,
        private readonly CacheManager $cacheManager,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * @param string $image what tells an image from another one: its content, or its address
     */
    public static function version(string $image): string
    {
        return substr(hash('xxh128', $image), 0, 16);
    }

    public function has(string $path): bool
    {
        return preg_match(self::PATH, $path) === 1 && is_file($this->folder . '/' . $path);
    }

    /**
     * @return string|null null for a path that is not one of a cover, or without a file
     */
    public function read(string $path): ?string
    {
        return $this->has($path) ? $this->filesystem->readFile($this->folder . '/' . $path) : null;
    }

    public function write(string $path, string $content): void
    {
        $this->filesystem->dumpFile($this->folder . '/' . $path, $content);
    }

    /**
     * Removes the covers of one folder, with what LiipImagine made of them.
     *
     * @param string  $folder "series/5"
     * @param ?string $keep   the version that stays
     */
    public function clean(string $folder, ?string $keep = null): void
    {
        if ($keep === null) {
            $this->filesystem->remove($this->folder . '/' . $folder);
            $this->cacheManager->remove([$folder], $this->filters);

            return;
        }
        foreach (glob($this->folder . '/' . $folder . '/*') ?: [] as $file) {
            if (basename($file) !== $keep) {
                $this->filesystem->remove($file);
                $this->cacheManager->remove([$folder . '/' . basename($file)], $this->filters);
            }
        }
    }
}
