<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * Rebuilding the .epub from a working copy: an unchanged copy gives back the same entries, in the same order, with
 * the same bytes; "mimetype" comes first, stored and exact (checked on the raw bytes); images and fonts already
 * compressed are stored, the rest is deflated; the new file replaces the book with one rename(), keeping a .bak
 * when asked, and nothing is left behind when something fails.
 */
class EpubPackerTest extends TestCase
{
    private EpubFixture $fixture;
    private EpubWorkspace $workspace;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->workspace = new EpubWorkspace($this->fixture->path('share'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testAnUnchangedWorkingCopyGivesBackTheSameEntriesOrderAndBytes(): void
    {
        $epub = EditorBook::create($this->fixture);
        $original = self::entriesOf($epub);
        $copy = $this->workspace->extract($epub, 1);

        $temporary = (new EpubPacker())->pack($copy, $epub);

        $this->assertSame(dirname($epub) . '/.Book.epub.editor-tmp', $temporary);
        $this->assertSame($original, self::entriesOf($temporary));
    }

    public function testMimetypeComesFirstStoredWithoutExtraFieldAndExact(): void
    {
        // An original whose mimetype is deflated, has a trailing line break and is not first
        $epub = $this->fixture->path('library/Bad.epub');
        mkdir(dirname($epub), 0777, true);
        $zip = new \ZipArchive();
        $zip->open($epub, \ZipArchive::CREATE);
        $zip->addFromString('META-INF/container.xml', EpubFixture::container(EditorBook::OPF_PATH));
        $zip->addFromString('mimetype', "application/epub+zip\n");
        $zip->addFromString(EditorBook::OPF_PATH, EditorBook::opf());
        $zip->close();
        $copy = $this->workspace->extract($epub, 1);

        $temporary = (new EpubPacker())->pack($copy, $epub);

        $header = file_get_contents($temporary, length: 58);
        $this->assertSame("PK\x03\x04", substr($header, 0, 4));
        $this->assertSame(0, unpack('v', substr($header, 8, 2))[1], 'stored');
        $this->assertSame(8, unpack('v', substr($header, 26, 2))[1]);
        $this->assertSame(0, unpack('v', substr($header, 28, 2))[1], 'no extra field');
        $this->assertSame('mimetypeapplication/epub+zip', substr($header, 30));
        $this->assertSame(['mimetype', 'META-INF/container.xml', EditorBook::OPF_PATH], array_keys(self::entriesOf($temporary)));
    }

    public function testCompressedMediaAreStoredAndTheRestIsDeflated(): void
    {
        $epub = EditorBook::create($this->fixture);
        $copy = $this->workspace->extract($epub, 1);

        $temporary = (new EpubPacker())->pack($copy, $epub);

        $zip = new \ZipArchive();
        $zip->open($temporary, \ZipArchive::RDONLY);
        $this->assertSame(\ZipArchive::CM_STORE, $zip->statName(EditorBook::COVER)['comp_method']);
        $this->assertSame(\ZipArchive::CM_STORE, $zip->statName(EditorBook::FONT)['comp_method']);
        $this->assertSame(\ZipArchive::CM_DEFLATE, $zip->statName(EditorBook::CHAPTER_1)['comp_method']);
        $this->assertSame(\ZipArchive::CM_DEFLATE, $zip->statName(EditorBook::OPF_PATH)['comp_method']);
        $zip->close();
        $this->assertTrue(EpubPacker::isStored('a/b.JPEG'));
        $this->assertFalse(EpubPacker::isStored('a/b.svg'));
    }

    public function testAnEditedFileIsInTheNewEpub(): void
    {
        $epub = EditorBook::create($this->fixture);
        $copy = $this->workspace->extract($epub, 1);
        $copy->write(EditorBook::STYLE, 'p { color: red; }');

        $temporary = (new EpubPacker())->pack($copy, $epub);

        $this->assertSame('p { color: red; }', self::entriesOf($temporary)[EditorBook::STYLE]);
    }

    public function testReplaceKeepsABackupAndLeavesNoTemporaryFile(): void
    {
        $epub = EditorBook::create($this->fixture);
        $before = file_get_contents($epub);
        $copy = $this->workspace->extract($epub, 1);
        $copy->write(EditorBook::STYLE, 'p { color: red; }');
        $packer = new EpubPacker();

        $packer->replace($packer->pack($copy, $epub), $epub, backup: true);

        $this->assertSame($before, file_get_contents($epub . '.bak'));
        $this->assertSame('p { color: red; }', self::entriesOf($epub)[EditorBook::STYLE]);
        $this->assertSame(0664, fileperms($epub) & 0777);
        $this->assertSame(['Book.epub', 'Book.epub.bak'], array_values(array_diff(scandir(dirname($epub)), ['.', '..'])));
    }

    public function testReplaceWithoutBackupKeepsTheOldBackup(): void
    {
        $epub = EditorBook::create($this->fixture);
        file_put_contents($epub . '.bak', 'the original');
        $copy = $this->workspace->extract($epub, 1);
        $packer = new EpubPacker();

        $packer->replace($packer->pack($copy, $epub), $epub, backup: false);

        $this->assertSame('the original', file_get_contents($epub . '.bak'));
    }

    public function testAMissingFileStopsThePackingAndLeavesNoTemporaryFile(): void
    {
        $epub = EditorBook::create($this->fixture);
        $copy = $this->workspace->extract($epub, 1);
        unlink($copy->pathOf(EditorBook::STYLE));

        try {
            (new EpubPacker())->pack($copy, $epub);
            $this->fail('A missing file was not noticed.');
        } catch (EpubReadException $e) {
            $this->assertStringContainsString(EditorBook::STYLE, $e->getMessage());
        }
        $this->assertFileDoesNotExist(dirname($epub) . '/.Book.epub.editor-tmp');
    }

    public function testTheCheckRefusesAFileWhoseMimetypeIsCompressedOrNotFirst(): void
    {
        $compressed = $this->fixture->path('compressed.epub');
        $zip = new \ZipArchive();
        $zip->open($compressed, \ZipArchive::CREATE);
        $zip->addFromString('mimetype', EpubPacker::MIMETYPE);
        $zip->setCompressionName('mimetype', \ZipArchive::CM_DEFLATE);
        $zip->close();

        try {
            (new EpubPacker())->check($compressed, ['mimetype']);
            $this->fail('A deflated mimetype passed the check.');
        } catch (EpubReadException) {
        }

        $this->expectException(EpubReadException::class);
        (new EpubPacker())->check($this->fixture->createFile('short.epub', 'PK'), ['mimetype']);
    }

    public function testTheCheckRefusesUnexpectedEntries(): void
    {
        $epub = EditorBook::create($this->fixture);
        $copy = $this->workspace->extract($epub, 1);
        $packer = new EpubPacker();
        $temporary = $packer->pack($copy, $epub);

        $this->expectException(EpubReadException::class);
        $packer->check($temporary, ['mimetype', 'something else']);
    }

    /**
     * @return array<string, string> entry name => content, in zip order
     */
    private static function entriesOf(string $path): array
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entries[$zip->getNameIndex($index)] = $zip->getFromIndex($index);
        }
        $zip->close();

        return $entries;
    }
}
