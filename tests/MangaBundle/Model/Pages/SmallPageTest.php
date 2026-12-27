<?php

namespace App\Tests\MangaBundle\Model\Pages;

use App\MangaBundle\Model\Pages\SmallPage;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmallPageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, int}> the original, width and height of the small one
     */
    public static function larger(): iterable
    {
        yield 'a page' => [MangaFixture::image('a', 1500, 2100), 1200, 1680];
        yield 'two pages in one image' => [MangaFixture::image('a', 3000, 2000), 1800, 1200];
        yield 'a PNG' => [MangaFixture::image('a', 1500, 2100, 'png') . str_repeat("\0", 100_000), 1200, 1680];
    }

    #[DataProvider('larger')]
    public function testALargePage(string $image, int $width, int $height): void
    {
        $small = SmallPage::from($image);

        $this->assertNotNull($small);
        $this->assertSame([$width, $height, IMAGETYPE_JPEG], array_slice((array) getimagesizefromstring($small), 0, 3));
    }

    public function testAPageWithoutABackgroundIsWhite(): void
    {
        $image = new \Imagick();
        $image->newImage(1500, 2100, 'transparent', 'png');

        $small = new \Imagick();
        $small->readImageBlob((string) SmallPage::from($image->getImageBlob() . str_repeat("\0", 100_000)));

        $this->assertSame(['r' => 255, 'g' => 255, 'b' => 255], array_slice($small->getImagePixelColor(600, 600)->getColor(), 0, 3));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function asTheyAre(): iterable
    {
        yield 'a page that is not larger' => [MangaFixture::image('a', 1200, 1800)];
        yield 'the strip of a manhwa' => [MangaFixture::image('a', 800, 6000)];
        yield 'an animation' => [MangaFixture::image('a', 1500, 2100, 'gif')];
        yield 'not an image' => ['<html></html>'];
        yield 'a broken PNG' => [substr(MangaFixture::image('a', 1500, 2100, 'png'), 0, 60)];
    }

    #[DataProvider('asTheyAre')]
    public function testTheOriginalIsSent(string $image): void
    {
        $this->assertNull(SmallPage::from($image));
    }
}
