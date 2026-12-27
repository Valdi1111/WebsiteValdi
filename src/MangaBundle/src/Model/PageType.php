<?php

namespace App\MangaBundle\Model;

/**
 * The real type of an image, by its content and not by its name.
 */
final class PageType
{
    /** Media type => format */
    private const array FORMATS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    /**
     * @param string $content the image, or at least its first bytes
     *
     * @return array{string, string}|null media type and format; null for anything else than an image that a browser
     *         shows as pixels
     */
    public static function detect(string $content): ?array
    {
        $type = new \finfo(FILEINFO_MIME_TYPE)->buffer($content);

        return isset(self::FORMATS[$type]) ? [$type, self::FORMATS[$type]] : null;
    }
}
