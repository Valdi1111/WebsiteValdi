<?php

namespace App\MangaBundle\Model;

/**
 * What a file is, by its name only.
 */
final class MangaFile
{
    /** The raster images that a browser shows */
    private const array IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
    private const array ARCHIVES = ['cbz', 'zip', 'cbr'];
    /** Something to read or to extract: an archive with one of these inside is not a list of pages */
    private const array DOCUMENTS = ['epub', 'mobi', 'azw3', 'pdf', 'cbz', 'cbr', 'cb7', 'zip', 'rar', '7z'];

    public static function isImage(string $name): bool
    {
        return in_array(self::extension($name), self::IMAGES, true);
    }

    public static function isArchive(string $name): bool
    {
        return in_array(self::extension($name), self::ARCHIVES, true);
    }

    public static function isDocument(string $name): bool
    {
        return in_array(self::extension($name), self::DOCUMENTS, true);
    }

    /**
     * Whether a segment of the path is hidden, or holds what macOS adds to the archives.
     */
    public static function isHidden(string $path): bool
    {
        return array_any(explode('/', $path), static fn (string $name): bool => str_starts_with($name, '.') || $name === '__MACOSX');
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}
