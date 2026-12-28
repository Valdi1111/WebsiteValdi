<?php

namespace App\MangaBundle\Service;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The covers that are not a first page: the ones of MangaBaka and the ones an admin sent. They are below
 * `{share_dir}/manga-covers`, which a deploy does not touch, as "series/5/{version}" and "parts/12/{version}"
 * (MetadataFieldsTrait::getCoverPath()). LiipImagine makes the images of the pages from them, under the same path.
 */
class CoverStore
{
    private const string PATH = '~^(?:series|parts)/\d+/[0-9a-f]{16}$~';

    private readonly Filesystem $filesystem;

    public function __construct(
        #[Autowire('%kernel.share_dir%/manga-covers')]
        private readonly string       $folder,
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
     * Removes the covers of a series or of a part, with what LiipImagine made of them.
     *
     * @param string  $folder "series/5"
     * @param ?string $keep   the version that stays
     */
    public function clean(string $folder, ?string $keep = null): void
    {
        if ($keep === null) {
            $this->filesystem->remove($this->folder . '/' . $folder);
            $this->cacheManager->remove([$folder], CoverUrlGenerator::FILTERS);

            return;
        }
        foreach (glob($this->folder . '/' . $folder . '/*') ?: [] as $file) {
            if (basename($file) !== $keep) {
                $this->filesystem->remove($file);
                $this->cacheManager->remove([$folder . '/' . basename($file)], CoverUrlGenerator::FILTERS);
            }
        }
    }
}
