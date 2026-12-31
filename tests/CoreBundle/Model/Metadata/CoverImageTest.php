<?php

namespace App\Tests\CoreBundle\Model\Metadata;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverImage;
use App\Tests\CoreBundle\TestImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CoverImageTest extends TestCase
{
    #[DataProvider('formats')]
    public function testEachFormatBecomesAJpeg(string $format): void
    {
        [$width, $height, $type] = getimagesizefromstring(CoverImage::make(TestImages::content('a', 200, 300, $format)));

        $this->assertSame([200, 300, IMAGETYPE_JPEG], [$width, $height, $type]);
    }

    /**
     * @return list<array{string}>
     */
    public static function formats(): array
    {
        return [['jpeg'], ['png'], ['webp']];
    }

    public function testALargeOneIsMadeSmaller(): void
    {
        $this->assertSame([1200, 1800], array_slice(getimagesizefromstring(CoverImage::make(TestImages::content('a', 2400, 3600))), 0, 2));
    }

    public function testWhatIsTransparentBecomesWhite(): void
    {
        $image = new \Imagick();
        $image->newImage(10, 10, 'transparent', 'png');

        $cover = new \Imagick();
        $cover->readImageBlob(CoverImage::make($image->getImageBlob()));

        $this->assertSame(['r' => 255, 'g' => 255, 'b' => 255], array_slice($cover->getImagePixelColor(5, 5)->getColor(), 0, 3));
    }

    /**
     * @return iterable<string, array{string, string}> content, message
     */
    public static function refused(): iterable
    {
        yield 'text' => ['<html></html>', 'must be a JPEG, PNG or WebP image'];
        yield 'another format' => [TestImages::content('a', format: 'gif'), 'must be a JPEG, PNG or WebP image'];
        yield 'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>', 'must be a JPEG, PNG or WebP image'];
        yield 'only the start of an image' => [substr(TestImages::content('a', 200, 300, 'png'), 0, 60), 'cannot be read'];
        $png = TestImages::content('a', format: 'png');
        // The size is in the header, after the signature, the length and the name of the first chunk
        yield 'too many pixels' => [substr_replace($png, pack('NN', 30000, 30000), 16, 8), 'too many pixels: 30000 x 30000'];
        $animation = new \Imagick();
        foreach (['red', 'blue'] as $color) {
            $animation->newImage(10, 10, $color, 'webp');
        }
        yield 'an animation' => [$animation->getImagesBlob(), 'An animated image'];
    }

    #[DataProvider('refused')]
    public function testWhatIsRefused(string $content, string $message): void
    {
        $this->expectException(MetadataException::class);
        $this->expectExceptionMessage($message);

        CoverImage::make($content);
    }
}
