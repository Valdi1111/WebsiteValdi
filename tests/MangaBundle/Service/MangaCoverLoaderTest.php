<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\CoverUrlGenerator;
use App\MangaBundle\Service\MangaCoverLoader;
use App\MangaBundle\Service\MangaFolder;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Imagine\Filter\FilterManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class MangaCoverLoaderTest extends KernelTestCase
{
    use MangaDatabaseTrait;

    private MangaFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        parent::tearDown();
    }

    public function testTheCoverIsTheFirstPage(): void
    {
        $first = MangaFixture::image('first', 40, 60, 'png');
        // The type comes from the content
        $this->fixture->archive('A/Chapter 1.zip', ['10.jpg' => MangaFixture::image('ten'), '2.jpg' => $first]);

        $cover = $this->loader()->find($this->createPart('Chapter 1.zip'));

        $this->assertSame([$first, 'image/png', 'png'], [$cover->getContent(), $cover->getMimeType(), $cover->getFormat()]);
    }

    public function testWhatHasNoCover(): void
    {
        $this->fixture->archive('A/text.zip', ['1.jpg' => '<html></html>']);
        $this->fixture->archive('A/empty.cbz', ['a.txt' => 'x']);
        $this->fixture->file('A/broken.cbz', 'x');

        foreach ([0, ...array_map($this->createPart(...), ['text.zip', 'empty.cbz', 'broken.cbz', 'missing.zip', '../../etc'])] as $id) {
            try {
                $this->loader()->find($id);
                $this->fail("Part $id");
            } catch (NotLoadableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAStoredCover(): void
    {
        $store = $this->store();
        $store->write('series/5/0123456789abcdef', $image = MangaFixture::image('cover', 40, 60));

        $cover = $this->loader()->find('series/5/0123456789abcdef');
        $this->assertSame([$image, 'image/jpeg', 'jpg'], [$cover->getContent(), $cover->getMimeType(), $cover->getFormat()]);

        $this->fixture->file('secret.jpg', $image);
        foreach (['series/6/0123456789abcdef', 'series/5/0123456789abcdee', 'series/5', 'series/5/../../secret.jpg', '12/0123456789abcdef', ''] as $path) {
            try {
                $this->loader()->find($path);
                $this->fail($path);
            } catch (NotLoadableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The page of a manhwa may be a long strip: the cover is its top, not a line of a few pixels.
     */
    public function testTheShapeOfTheCovers(): void
    {
        self::bootKernel();
        $filters = static::getContainer()->get(FilterManager::class);
        foreach (['page' => [1000, 1500], 'strip' => [800, 9000], 'spread' => [2000, 1500]] as $name => [$width, $height]) {
            $this->fixture->archive("A/$name.zip", ['1.jpg' => MangaFixture::image($name, $width, $height)]);
            $cover = $this->loader()->find($this->createPart("$name.zip"));
            $sizes = array_map(static fn (string $filter): array => array_slice(getimagesizefromstring($filters->applyFilter($cover, $filter)->getContent()), 0, 2), CoverUrlGenerator::FILTERS);

            $this->assertSame($name === 'spread' ? [[300, 225], [600, 450]] : [[300, 450], [600, 900]], $sizes, $name);
        }
    }

    public function testALargeJpegIsMadeSmallerFirst(): void
    {
        $this->fixture->archive('A/strip.zip', ['1.jpg' => MangaFixture::image('strip', 800, 9000)]);
        $this->fixture->archive('A/small.zip', ['1.jpg' => $small = MangaFixture::image('small', 500, 9000)]);

        $strip = $this->loader()->find($this->createPart('strip.zip'));

        $this->assertSame([600, 900], array_slice(getimagesizefromstring($strip->getContent()), 0, 2));
        $this->assertSame('image/jpeg', $strip->getMimeType());
        $this->assertSame($small, $this->loader()->find($this->createPart('small.zip'))->getContent());
    }

    private function loader(): MangaCoverLoader
    {
        return new MangaCoverLoader($this->partRepository(), new MangaFolder(), $this->store());
    }

    private function store(): CoverStore
    {
        return new CoverStore($this->fixture->root . '/covers', $this->createStub(CacheManager::class));
    }

    private function createPart(string $path): int
    {
        $this->save($part = new Part(new Series($this->library(folder: $this->fixture->root), 'A'), $path, PartType::Archive));

        return $part->getId();
    }
}
