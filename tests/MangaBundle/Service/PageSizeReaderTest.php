<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\PageSizeReader;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class PageSizeReaderTest extends TestCase
{
    private MangaFixture $fixture;
    private ArrayAdapter $cache;
    private Part $part;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->cache = new ArrayAdapter();
        $this->part = new Part(new Series(MangaFixture::library(), 'A'), 'a.zip', PartType::Archive);
        new \ReflectionProperty(Part::class, 'id')->setValue($this->part, 7);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testTheSizeOfEachPage(): void
    {
        $jpeg = MangaFixture::image('a', 50, 80);
        $pages = ArchivePages::read($this->fixture->archive('a.zip', [
            '1.jpg' => $jpeg,
            '2.webp' => MangaFixture::image('b', 60, 90, 'webp'),
            '3.jpg' => 'not an image',
            // Metadata longer than the first read
            '4.jpg' => substr($jpeg, 0, 2) . str_repeat("\xFF\xEB" . pack('n', 60002) . str_repeat('x', 60000), 3) . substr($jpeg, 2),
        ]));

        $this->assertSame([
            ['width' => 50, 'height' => 80],
            ['width' => 60, 'height' => 90],
            ['width' => null, 'height' => null],
            ['width' => 50, 'height' => 80],
        ], new PageSizeReader($this->cache)->read($this->part, $pages));
    }

    public function testASlowDiskDoesNotHoldTheReader(): void
    {
        $pages = ArchivePages::read($this->fixture->archive('a.zip', ['1.jpg', '2.jpg']));

        $this->assertSame([null, null], array_column(new PageSizeReader($this->cache, 0)->read($this->part, $pages), 'width'), 'No time to read');
        $this->assertSame([20, 20], array_column(new PageSizeReader($this->cache)->read($this->part, $pages), 'width'), 'The next request goes on');
        $this->assertSame([20, 20], array_column(new PageSizeReader($this->cache, 0)->read($this->part, $pages), 'width'), 'From the cache');
    }

    public function testAnotherVersionIsReadAgain(): void
    {
        $reader = new PageSizeReader($this->cache);
        $reader->read($this->part, ArchivePages::read($this->fixture->archive('a.zip', ['1.jpg'])));

        $pages = ArchivePages::read($this->fixture->archive('a.zip', ['1.jpg' => MangaFixture::image('a', 99, 99), '2.jpg' => MangaFixture::image('b', 11, 11)]));

        $this->assertSame([99, 11], array_column($reader->read($this->part, $pages), 'width'));
    }
}
