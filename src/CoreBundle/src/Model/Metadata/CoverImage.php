<?php

namespace App\CoreBundle\Model\Metadata;

use App\CoreBundle\Exception\MetadataException;

/**
 * An image from outside that becomes a cover. It is made again as a JPEG: this shows that it is really an image, and
 * leaves out what else is in the file.
 */
final class CoverImage
{
    public const int MAX_BYTES = 10 * 1024 * 1024;
    /** A small file can hold an image that fills the memory */
    private const int MAX_PIXELS = 50_000_000;
    /** Twice the largest cover of the sites (manga_cover, books_cover) */
    private const int WIDTH = 1200;
    private const int QUALITY = 90;

    /**
     * @return string a JPEG
     *
     * @throws MetadataException
     */
    public static function make(string $content): string
    {
        [$width, $height, $type] = @getimagesizefromstring($content) ?: [0, 0, null];
        if ($width < 1 || $height < 1 || !in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw MetadataException::invalid('The cover must be a JPEG, PNG or WebP image.');
        }
        if ($width * $height > self::MAX_PIXELS) {
            throw MetadataException::invalid(sprintf('The image has too many pixels: %d x %d.', $width, $height));
        }
        try {
            $image = new \Imagick();
            // Reading an animation would decode all of its images
            $image->pingImageBlob($content);
            if ($image->getNumberImages() !== 1) {
                throw MetadataException::invalid('An animated image cannot be a cover.');
            }
            $image->clear();

            $image->readImageBlob($content);
            $image->autoOrient();
            $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
            if ($image->getImageWidth() > self::WIDTH) {
                $image->resizeImage(self::WIDTH, 0, \Imagick::FILTER_TRIANGLE, 1);
            }
            $image->setImageBackgroundColor('white');
            $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            $image->stripImage();
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(self::QUALITY);

            return $image->getImageBlob();
        } catch (\ImagickException $e) {
            throw MetadataException::invalid('The image cannot be read.', $e);
        }
    }
}
