<?php

namespace App\Tests\MangaBundle\Service\Convert;

use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Service\Convert\CbrConverter;
use App\MangaBundle\Service\Convert\RarExtractor;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\ExecutableFinder;

/**
 * A .cbr that becomes a .cbz, with a script in the place of `unrar`. After any error the .cbr is there, and nothing else.
 */
class CbrConverterTest extends TestCase
{
    use FakeUnrarTrait;

    private MangaFixture $fixture;
    private MangaFixture $temporary;
    private string $file;

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->tools = new MangaFixture();
        $this->temporary = new MangaFixture();
        // unrar would take the "?" and the "*" for a pattern
        $this->file = $this->fixture->file('Perché? [1]*.CBR', self::rar());
    }

    protected function tearDown(): void
    {
        chmod($this->fixture->root, 0777);
        $this->fixture->cleanup();
        $this->tools->cleanup();
        $left = glob($this->temporary->root . '/*');
        $this->temporary->cleanup();
        $this->assertSame([], $left, 'The temporary folder is always removed');
    }

    public function testThePagesInTheirOrder(): void
    {
        $pages = ['p10.jpg' => MangaFixture::image('10'), 'inner/p2.png' => MangaFixture::image('2', format: 'png'), 'inner/p1.jpg' => MangaFixture::image('1')];

        $target = new CbrConverter($this->unrar($pages + ['ComicInfo.xml' => '<x/>', 'notes.txt' => 'x', 'inner/Group.NFO' => 'x', 'Thumbs.db' => 'x', 'inner/desktop.ini' => 'x', '__MACOSX/p1.jpg' => 'x', '.hidden.jpg' => 'x']), $this->temporary->root)->convert($this->file);

        $this->assertSame($this->fixture->root . '/Perché? [1]*.cbz', $target);
        $this->assertSame(['Perché? [1]*.cbz'], $this->files());
        $zip = new \ZipArchive();
        $zip->open($target);
        $entries = array_map($zip->statIndex(...), range(0, $zip->numFiles - 1));
        $this->assertSame(['ComicInfo.xml', 'inner/p1.jpg', 'inner/p2.png', 'p10.jpg'], array_column($entries, 'name'));
        $this->assertSame([\ZipArchive::CM_STORE], array_values(array_unique(array_column($entries, 'comp_method'))), 'Images are already compressed');
        foreach ($pages as $name => $content) {
            $this->assertSame($content, $zip->getFromName($name));
        }
        $this->assertSame(3, ArchivePages::read($target)->count());
        $this->assertSame(0664, fileperms($target) & 0777);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}> what the archive holds besides a page, and the file
     *         that stops it
     */
    public static function filesThatWouldBeLost(): iterable
    {
        yield 'archives' => [['Vol 2.cbz' => 'x', 'Vol 10.cbr' => 'x'], 'Vol 2.cbz'];
        yield 'a book' => [['extra/art.pdf' => 'x'], 'extra/art.pdf'];
        yield 'an image the site does not read' => [['02.bmp' => 'x'], '02.bmp'];
        yield 'images of several types' => [['05.jfif' => 'x', '03.jxl' => 'x', '04.tif' => 'x'], '03.jxl'];
        yield 'a long text' => [['book.txt' => str_repeat('x', 70_000)], 'book.txt'];
        yield 'no extension' => [['data' => 'x'], 'data'];
    }

    /**
     * @param array<string, string> $entries
     */
    #[DataProvider('filesThatWouldBeLost')]
    public function testWhatWouldBeLostStopsIt(array $entries, string $name): void
    {
        $this->assertFails(sprintf('It also holds "%s", which would be lost: convert it by hand.', $name), $this->unrar(['01.jpg' => MangaFixture::image()] + $entries));

        $this->assertSame([basename($this->file)], $this->files());
    }

    public function testALinkInTheArchiveIsNotFollowed(): void
    {
        $secret = $this->tools->file('secret.jpg', 'secret');

        $this->assertFails('It also holds "2.jpg", which would be lost: convert it by hand.', $this->unrar(['1.jpg' => MangaFixture::image()], "ln -s '$secret' \"$7/2.jpg\"\nln -s '{$this->tools->root}' \"$7/folder\""));

        $this->assertStringEqualsFile($secret, 'secret');
        $this->assertSame([basename($this->file)], $this->files());
    }

    /**
     * unrar gives the files the modes they had when the archive was made.
     */
    public function testModesThatForbidToRead(): void
    {
        $entries = ['a/01.jpg' => MangaFixture::image('1'), 'a/b/02.jpg' => MangaFixture::image('2')];
        foreach (['chmod 555 "$7/a"', 'chmod 000 "$7/a/01.jpg" "$7/a/b" "$7/a"'] as $modes) {
            $target = new CbrConverter($this->unrar($entries, $modes), $this->temporary->root)->convert($this->file);
            $this->assertSame(2, ArchivePages::read($target)->count());
            unlink($target);
            $this->file = $this->fixture->file(basename($this->file), self::rar());
        }

        $this->assertFails('The archive is damaged, or cannot be extracted (unrar ended with the code 3).', $this->unrar($entries, 'chmod 000 "$7/a"; exit 3'));
    }

    public function testWhatMakesItFail(): void
    {
        $page = ['1.jpg' => MangaFixture::image()];
        foreach ([
            'The archive is protected by a password.' => $this->unrar([], 'exit 11'),
            'The archive is damaged, or cannot be extracted (unrar ended with the code 3).' => $this->unrar($page, 'exit 3'),
            'There are no images in the archive.' => $this->unrar(['notes.txt' => 'x']),
            'Its extraction took more than 1 seconds, and was stopped.' => $this->unrar($page, 'exec sleep 5', 1),
            'The .cbr was deleted during its conversion.' => $this->unrar($page, "mv '{$this->file}' '{$this->file}.away'"),
            'The program "unrar" is not installed on the server: a .cbr cannot be converted without it.' => new RarExtractor('/nothing/unrar'),
        ] as $message => $extractor) {
            $this->assertFails($message, $extractor);
            if (file_exists($this->file . '.away')) {
                rename($this->file . '.away', $this->file);
            }
            $this->assertSame([basename($this->file)], $this->files(), $message);
        }
    }

    /**
     * The fake script does what this test expects of unrar: here is the real one.
     */
    public function testWithTheRealProgram(): void
    {
        if (new ExecutableFinder()->find('unrar') === null) {
            $this->markTestSkipped('unrar is not installed');
        }
        $image = MangaFixture::image('x');
        foreach ([0755, 0555, 0] as $mode) {
            file_put_contents($this->file, self::rarOf(['Capitolo è/1.jpg' => [0100644, $image], 'Capitolo è' => [0040000 | $mode, ''], 'info.txt' => [0100000, 'x']]));

            $target = new CbrConverter(new RarExtractor(), $this->temporary->root)->convert($this->file);

            $this->assertSame([basename($target)], $this->files());
            $zip = new \ZipArchive();
            $zip->open($target);
            $this->assertSame([1, $image], [$zip->numFiles, $zip->getFromName('Capitolo è/1.jpg')], decoct($mode));
            unlink($target);
        }

        $this->fixture->file(basename($this->file), substr(self::rarOf(['1.jpg' => [0100644, $image]]), 0, -40));
        $this->expectException(MangaException::class);
        $this->expectExceptionMessage('The archive is damaged');
        new CbrConverter(new RarExtractor(), $this->temporary->root)->convert($this->file);
    }

    /**
     * An archive as RAR 4 made them on Unix, without compression.
     *
     * @param array<string, array{int, string}> $entries mode and content by name, a folder after what is inside
     */
    private static function rarOf(array $entries): string
    {
        $block = static function (int $type, int $flags, string $body, string $data = ''): string {
            $head = pack('Cvv', $type, $flags, 7 + strlen($body)) . $body;

            return pack('v', crc32($head) & 0xFFFF) . $head . $data;
        };
        $rar = "Rar!\x1A\x07\x00" . $block(0x73, 0, str_repeat("\0", 6));
        foreach ($entries as $name => [$mode, $data]) {
            $body = pack('VVCVVCCvV', strlen($data), strlen($data), 3, crc32($data), 0x5C210000, 20, 0x30, strlen($name), $mode) . $name;
            $rar .= $block(0x74, 0x8000 | (($mode & 0170000) === 0040000 ? 0xE0 : 0), $body, $data);
        }

        return $rar . $block(0x7B, 0x4000, '');
    }

    public function testAProgramThatIsNotInThePath(): void
    {
        $this->assertFails('The program "unrar" is not installed on the server: a .cbr cannot be converted without it.', new RarExtractor('no-such-unrar'));
    }

    public function testNoFileIsWrittenOver(): void
    {
        $taken = $this->fixture->file('Perché? [1]*.cbz', 'mine');
        $this->assertFails('There is already a "Perché? [1]*.cbz" next to it.', $this->unrar(['1.jpg' => MangaFixture::image()]));
        $this->assertStringEqualsFile($taken, 'mine');

        unlink($taken);
        $this->assertFails('There is already a "Perché? [1]*.cbz" next to it.', $this->unrar(['1.jpg' => MangaFixture::image()], "printf mine > '$taken'"));
        $this->assertStringEqualsFile($taken, 'mine', 'Also when it comes during the conversion');
        $this->assertSame([basename($this->file), basename($taken)], $this->files());
    }

    public function testAFolderThatCannotBeWritten(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('root writes everywhere');
        }
        chmod($this->fixture->root, 0555);

        $this->assertFails('The site cannot write in the folder of this file.', $this->unrar(['1.jpg' => MangaFixture::image()]));
    }

    private function assertFails(string $message, RarExtractor $extractor): void
    {
        try {
            new CbrConverter($extractor, $this->temporary->root)->convert($this->file);
            $this->fail("It did not fail: $message");
        } catch (MangaException $e) {
            $this->assertSame([$message, Response::HTTP_UNPROCESSABLE_ENTITY], [$e->getMessage(), $e->getStatusCode()]);
        }
    }

    /**
     * @return list<string> also the hidden ones
     */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->fixture->root) ?: [], ['.', '..']));
    }
}
