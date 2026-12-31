<?php

namespace App\CoreBundle\Model\Metadata;

/**
 * The address of an image of MangaBaka, for any of the widths it makes.
 */
final class CoverAddress
{
    /** What the server downloads never depends on another host */
    private const string PATTERN = '~^https://(?:[a-z0-9-]+\.)*mangabaka\.(?:org|dev)/[^\s"<>]+$~';

    /**
     * @param mixed $image the object of an answer that has a `url_template`
     *
     * @return string|null the template, null without an image of its own
     */
    public static function read(mixed $image): ?string
    {
        $template = is_array($image) ? $image['url_template'] ?? null : null;

        return is_string($template) && strlen($template) <= 500 && preg_match(self::PATTERN, $template) === 1 ? $template : null;
    }

    /**
     * @param int $width 120, 180, 240, 280, 360, 480, 560, 720 or 960. The image is never larger than the original
     */
    public static function url(string $template, int $width): string
    {
        return strtr($template, ['{width}' => (string) $width, '{format}' => 'jpg']);
    }
}
