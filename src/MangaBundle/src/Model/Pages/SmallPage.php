<?php

namespace App\MangaBundle\Model\Pages;

/**
 * A page for the screen of a phone. The original is often 1.5 MB: this one is about a third.
 */
final class SmallPage
{
    /** Pixels of the shorter side: a double page can still be read, and the strips of a manhwa stay as they are */
    private const int SIDE = 1200;
    private const int QUALITY = 82;

    /**
     * @return string|null a JPEG (a WebP is smaller, but takes twice the time), or null to send the original: when it is
     *         not larger, or neither a JPEG nor a PNG, which are the heavy ones and have no animation
     */
    public static function from(string $image): ?string
    {
        [$width, $height, $type] = @getimagesizefromstring($image) ?: [0, 0, null];
        $scale = self::SIDE / max(1, min($width, $height));
        if ($scale >= 1 || !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return null;
        }

        $width = (int) round($width * $scale);
        $height = (int) round($height * $scale);
        try {
            $small = new \Imagick();
            // The JPEG is decoded at a smaller size, when there is one that is enough
            $small->setOption('jpeg:size', $width . 'x' . $height);
            $small->readImageBlob($image);
            $small->resizeImage($width, $height, \Imagick::FILTER_TRIANGLE, 1);
            $small->setImageBackgroundColor('white');
            $small->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            $small->setImageFormat('jpeg');
            $small->setImageCompressionQuality(self::QUALITY);
            $content = $small->getImageBlob();
        } catch (\ImagickException) {
            return null;
        }

        return strlen($content) < strlen($image) ? $content : null;
    }
}
