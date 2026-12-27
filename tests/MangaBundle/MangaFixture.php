<?php

namespace App\Tests\MangaBundle;

use App\MangaBundle\Entity\Library;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The temporary folder of a library, with real images, archives and folders. Call cleanup() at the end of the test.
 */
final class MangaFixture
{
    public readonly string $root;
    private readonly Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
        $this->root = sys_get_temp_dir() . '/manga-test-' . bin2hex(random_bytes(4));
        $this->filesystem->mkdir($this->root);
    }

    public function cleanup(): void
    {
        $this->filesystem->remove($this->root);
    }

    /**
     * A library as it is once it is saved.
     */
    public static function library(int $id = 1, string $folder = '/manga', string $name = 'Manga'): Library
    {
        $library = new Library($name, $folder);
        new \ReflectionProperty($library, 'id')->setValue($library, $id);

        return $library;
    }

    /**
     * The bytes of an image. Its color comes from the text, so that two pages are different.
     */
    public static function image(string $text = '', int $width = 20, int $height = 30, string $format = 'jpeg'): string
    {
        $image = new \Imagick();
        $image->newImage($width, $height, new \ImagickPixel('#' . substr(md5($text), 0, 6)), $format);

        return $image->getImageBlob();
    }

    public function file(string $path, string $content): string
    {
        $this->filesystem->dumpFile($this->root . '/' . $path, $content);

        return $this->root . '/' . $path;
    }

    /**
     * @param array<string, string>|list<string> $entries content by name, or names of images
     */
    public function archive(string $path, array $entries): string
    {
        $file = $this->file($path, '');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            is_int($name) ? $zip->addFromString($content, self::image($content)) : $zip->addFromString($name, $content);
        }
        $zip->close();

        return $file;
    }

    /**
     * @param list<string> $names of images
     */
    public function folder(string $path, array $names): string
    {
        foreach ($names as $name) {
            $this->file($path . '/' . $name, self::image($name));
        }

        return $this->root . '/' . $path;
    }

    /**
     * Gives a file or a folder another time, as a change a while later does.
     */
    public function touch(string $path, int $time): void
    {
        touch($this->root . '/' . $path, $time);
        clearstatcache();
    }

    public function remove(string $path): void
    {
        $this->filesystem->remove($this->root . '/' . $path);
        clearstatcache();
    }
}
