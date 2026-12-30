<?php

namespace App\Tests\CoreBundle\Service\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Service\FileManager\ThumbnailMaker;
use App\Tests\CoreBundle\TestImages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The images go through Imagick, as in production. ffmpeg and ffprobe are scripts: the CI does not have them.
 */
class ThumbnailMakerTest extends TestCase
{
    private string $tempDir;
    private Filesystem $fs;
    private ArrayAdapter $cache;
    private LockFactory $lockFactory;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tempDir = sys_get_temp_dir() . '/core-fm-thumbnail-test-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->tempDir);
        $this->cache = new ArrayAdapter();
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->tempDir);
    }

    private function maker(string $ffmpeg = '/nonexistent/ffmpeg', string $ffprobe = '/nonexistent/ffprobe', int $processTimeout = 5): ThumbnailMaker
    {
        return new ThumbnailMaker($this->cache, $this->lockFactory, $ffmpeg, $ffprobe, $processTimeout);
    }

    /**
     * A shell script that counts its runs in "{name}.runs", with its arguments, one for each line.
     */
    private function script(string $name, string $body): string
    {
        $path = $this->tempDir . '/' . $name;
        $this->fs->dumpFile($path, "#!/bin/sh\nprintf '%s\\n' \"\$@\" '--' >> '$path.runs'\n" . $body . "\n");
        chmod($path, 0755);

        return $path;
    }

    /**
     * @return list<list<string>> the arguments of each run
     */
    private function runs(string $script): array
    {
        $runs = is_file($script . '.runs') ? explode("--\n", (string) file_get_contents($script . '.runs')) : [''];
        array_pop($runs);

        return array_map(static fn (string $run): array => explode("\n", rtrim($run)), $runs);
    }

    public function testAnImageIsReducedInsideTheSizeAndASmallOneKeepsItsOwn(): void
    {
        foreach (['png', 'jpeg', 'gif', 'webp'] as $format) {
            self::assertSame([320, 160, 'image/webp'], TestImages::describe((string) $this->maker()->get(TestImages::image($this->tempDir, $format, 800, 400), 'image')), $format);
        }
        self::assertSame([160, 320, 'image/webp'], TestImages::describe((string) $this->maker()->get(TestImages::image($this->tempDir, 'png', 400, 800), 'image')));
        self::assertSame([20, 10, 'image/webp'], TestImages::describe((string) $this->maker()->get(TestImages::image($this->tempDir, 'png', 20, 10), 'image')));
    }

    public function testAPhotoTakenOnItsSideIsTurned(): void
    {
        $thumbnail = $this->maker()->get(TestImages::jpegWithOrientation($this->tempDir, 800, 400, 6), 'image');

        self::assertSame([160, 320, 'image/webp'], TestImages::describe((string) $thumbnail));
    }

    public function testAnAnimationGivesItsFirstFrame(): void
    {
        $thumbnail = new \Imagick();
        $thumbnail->readImageBlob((string) $this->maker()->get(TestImages::animatedWebp($this->tempDir), 'image'));

        self::assertSame(1, $thumbnail->getNumberImages());
        self::assertGreaterThan(200, $thumbnail->getImagePixelColor(5, 5)->getColor()['r']);
    }

    /**
     * ImageMagick gives a meaning to these in a file name.
     */
    #[DataProvider('hardNames')]
    public function testTheNameOfTheFileIsNeverRead(string $name): void
    {
        $path = $this->tempDir . '/' . $name;
        $this->fs->rename(TestImages::image($this->tempDir, 'png', 40, 20), $path);

        self::assertSame([40, 20, 'image/webp'], TestImages::describe((string) $this->maker()->get($path, 'image')));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function hardNames(): iterable
    {
        foreach (['page %03d.png', 'page [1].png', 'page[0].png', 'svg:page.png', "it's \"a\" \$page *?.png", 'pagina è 日本.png', '-page.png'] as $name) {
            yield $name => [$name];
        }
    }

    public function testWhatIsNotAnImageHasNoThumbnailWhateverItsName(): void
    {
        $svg = $this->tempDir . '/drawing.png';
        $this->fs->dumpFile($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20"><rect width="40" height="20"/></svg>');
        self::assertNull($this->maker()->get($svg, 'image'));

        $text = $this->tempDir . '/text.jpg';
        $this->fs->dumpFile($text, 'not an image');
        self::assertNull($this->maker()->get($text, 'image'));
        self::assertNull($this->maker()->get($text, 'code'));
    }

    public function testAnImageWithTooManyPixelsIsNotOpened(): void
    {
        // The header of a PNG of 20,000 x 20,000 px: the pixels are not there
        $header = 'IHDR' . pack('NN', 20_000, 20_000) . "\x08\x02\x00\x00\x00";
        $path = $this->tempDir . '/huge.png';
        $this->fs->dumpFile($path, "\x89PNG\r\n\x1a\n" . pack('N', 13) . $header . pack('N', crc32($header)));
        self::assertSame(20_000, getimagesize($path)[0]);

        self::assertNull($this->maker()->get($path, 'image'));
    }

    public function testAVideoGivesTheFrameAtAFifthOfItsLength(): void
    {
        $video = $this->tempDir . '/ep 01 [1080p].mkv';
        $this->fs->dumpFile($video, 'video');
        $ffprobe = $this->script('ffprobe', 'echo 1420.05');
        $ffmpeg = $this->script('ffmpeg', "printf 'webp bytes'");

        self::assertSame('webp bytes', $this->maker($ffmpeg, $ffprobe)->get($video, 'video'));

        [$arguments] = $this->runs($ffmpeg);
        self::assertSame('284.01', $arguments[array_search('-ss', $arguments, true) + 1]);
        self::assertSame($video, $arguments[array_search('-i', $arguments, true) + 1]);
        self::assertContains($video, $this->runs($ffprobe)[0]);
    }

    public function testAThumbnailIsMadeOnceUntilTheFileChanges(): void
    {
        $video = $this->tempDir . '/clip.mp4';
        $this->fs->dumpFile($video, 'video');
        $ffmpeg = $this->script('ffmpeg', "printf 'webp bytes'");
        $maker = $this->maker($ffmpeg);

        $maker->get($video, 'video');
        self::assertSame('webp bytes', $maker->get($video, 'video'));
        self::assertCount(1, $this->runs($ffmpeg));

        touch($video, time() - 100);
        clearstatcache();
        $maker->get($video, 'video');
        self::assertCount(2, $this->runs($ffmpeg));
    }

    /**
     * @param string $body what ffmpeg does
     */
    #[DataProvider('failures')]
    public function testAFailureIsNotTriedAgain(string $body): void
    {
        $video = $this->tempDir . '/broken.mp4';
        $this->fs->dumpFile($video, 'video');
        $ffmpeg = $this->script('ffmpeg', $body);
        $maker = $this->maker($ffmpeg, processTimeout: 1);

        self::assertNull($maker->get($video, 'video'));
        self::assertNull($maker->get($video, 'video'));
        self::assertCount(1, $this->runs($ffmpeg));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failures(): iterable
    {
        yield 'an error' => ["printf 'half a picture'; exit 1"];
        yield 'nothing written' => ['exit 0'];
        yield 'too long' => ['exec sleep 5'];
    }

    public function testTwoAreMadeAtTheSameTimeAtMost(): void
    {
        $image = TestImages::image($this->tempDir, 'png', 800, 400);
        $first = $this->lockFactory->createLock('file_manager_thumbnail_0');
        $second = $this->lockFactory->createLock('file_manager_thumbnail_1');
        $first->acquire();
        $second->acquire();

        try {
            $this->maker()->get($image, 'image');
            self::fail('A third thumbnail was made.');
        } catch (FileManagerException $e) {
            self::assertSame([503, ['Retry-After' => '1']], [$e->getStatusCode(), $e->getHeaders()]);
        }

        // It is not a failure of the file
        $second->release();
        self::assertNotNull($this->maker()->get($image, 'image'));

        // One already made needs no turn, and the turn was given back
        self::assertTrue($second->acquire());
        self::assertNotNull($this->maker()->get($image, 'image'));
    }
}
