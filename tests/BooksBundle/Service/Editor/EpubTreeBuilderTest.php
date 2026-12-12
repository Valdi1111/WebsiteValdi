<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * The Book Browser's list of files, read from a real working copy: each file in its virtual group, Text in spine
 * order (then the text files out of the spine), the package document apart, the files the manifest does not list
 * in Misc, the obfuscated fonts and the modified files marked. Also the spine as EpubPackageReader reads it, and
 * META-INF/encryption.xml (font obfuscation versus DRM).
 */
class EpubTreeBuilderTest extends TestCase
{
    private EpubFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testTheSpineIsReadWithItsLinearFlagAndToc(): void
    {
        $copy = (new EpubWorkspace($this->fixture->path('share')))->extract(EditorBook::create($this->fixture), 1);

        $package = (new EpubPackageReader())->read($copy);

        $this->assertSame([
            ['idref' => 'ch2', 'linear' => true],
            ['idref' => 'ch1', 'linear' => true],
            ['idref' => 'ch3', 'linear' => false],
        ], $package->spine);
        $this->assertNull($package->spineTocId);
    }

    public function testFilesAreGroupedAndOrderedLikeSigil(): void
    {
        $copy = (new EpubWorkspace($this->fixture->path('share')))->extract(EditorBook::create($this->fixture), 1);
        $package = (new EpubPackageReader())->read($copy);

        $files = (new EpubTreeBuilder())->build($copy, $package, EpubEncryption::none(), [EditorBook::STYLE]);

        $this->assertSame([
            [EditorBook::CHAPTER_2, 'text'],
            [EditorBook::CHAPTER_1, 'text'],
            [EditorBook::CHAPTER_3, 'text'],
            [EditorBook::NAV, 'text'],
            [EditorBook::STYLE, 'styles'],
            [EditorBook::COVER, 'images'],
            [EditorBook::FONT, 'fonts'],
            [EditorBook::OPF_PATH, 'package'],
            ['mimetype', 'misc'],
            ['META-INF/container.xml', 'misc'],
            [EditorBook::EXTRA, 'misc'],
        ], array_map(static fn (array $file): array => [$file['path'], $file['group']], $files));

        $byPath = array_column($files, null, 'path');
        $this->assertSame(['ch2', 0, true], [$byPath[EditorBook::CHAPTER_2]['manifest_id'], $byPath[EditorBook::CHAPTER_2]['spine_index'], $byPath[EditorBook::CHAPTER_2]['linear']]);
        $this->assertFalse($byPath[EditorBook::CHAPTER_3]['linear']);
        $this->assertNull($byPath[EditorBook::NAV]['spine_index']);
        $this->assertTrue($byPath[EditorBook::STYLE]['modified']);
        $this->assertFalse($byPath[EditorBook::CHAPTER_1]['modified']);
        $this->assertFalse($byPath[EditorBook::EXTRA]['in_manifest']);
        $this->assertTrue($byPath[EditorBook::OPF_PATH]['in_manifest']);
        $this->assertSame('application/oebps-package+xml', $byPath[EditorBook::OPF_PATH]['media_type']);
        $this->assertSame('text/plain', $byPath[EditorBook::EXTRA]['media_type']);
        $this->assertSame(['text' => true, 'size' => strlen(EpubFixture::PNG)], ['text' => $byPath[EditorBook::CHAPTER_1]['text'], 'size' => $byPath[EditorBook::COVER]['size']]);
        $this->assertFalse($byPath[EditorBook::COVER]['text']);
        $this->assertFalse($byPath['mimetype']['text'], 'the Save always writes mimetype itself');
    }

    public function testWithoutAReadablePackageEveryFileStillShows(): void
    {
        $copy = (new EpubWorkspace($this->fixture->path('share')))->extract(EditorBook::create($this->fixture), 1);

        $files = (new EpubTreeBuilder())->build($copy, null, EpubEncryption::none(), []);

        $this->assertCount(11, $files);
        $byPath = array_column($files, null, 'path');
        $this->assertSame('text', $byPath[EditorBook::CHAPTER_1]['group']);
        $this->assertSame('package', $byPath[EditorBook::OPF_PATH]['group']);
        $this->assertSame('image/png', $byPath[EditorBook::COVER]['media_type']);
    }

    public function testObfuscatedFontsAreMarkedAndDrmIsTold(): void
    {
        $encryption = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#">
              <enc:EncryptedData>
                <enc:EncryptionMethod Algorithm="http://www.idpf.org/2008/embedding"/>
                <enc:CipherData><enc:CipherReference URI="OEBPS/Fonts/serif.woff2"/></enc:CipherData>
              </enc:EncryptedData>
            </encryption>
            XML;
        $epub = $this->fixture->create(EditorBook::opf(), EditorBook::entries() + [EpubEncryption::PATH => $encryption], 'library/Fonts.epub', EditorBook::OPF_PATH);
        $copy = (new EpubWorkspace($this->fixture->path('share')))->extract($epub, 1);
        $read = EpubEncryption::read($copy);

        $files = (new EpubTreeBuilder())->build($copy, (new EpubPackageReader())->read($copy), $read, []);

        $byPath = array_column($files, null, 'path');
        $this->assertTrue($byPath[EditorBook::FONT]['obfuscated']);
        $this->assertFalse($byPath[EditorBook::COVER]['obfuscated']);
        $this->assertSame(EpubEncryption::IDPF_FONT_OBFUSCATION, $read->getObfuscation('oebps/fonts/SERIF.woff2'));
        $this->assertSame([], $read->getDrmEntries());
    }

    public function testOtherAlgorithmsAreDrm(): void
    {
        $encryption = <<<XML
            <encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#">
              <enc:EncryptedData>
                <enc:EncryptionMethod Algorithm="http://www.w3.org/2001/04/xmlenc#aes128-cbc"/>
                <enc:CipherData><enc:CipherReference URI="OEBPS/Text/chapter1.xhtml"/></enc:CipherData>
              </enc:EncryptedData>
              <enc:EncryptedData>
                <enc:EncryptionMethod Algorithm="http://ns.adobe.com/pdf/enc#RC"/>
                <enc:CipherData><enc:CipherReference URI="OEBPS/Fonts/serif.woff2"/></enc:CipherData>
              </enc:EncryptedData>
            </encryption>
            XML;
        $epub = $this->fixture->create(EditorBook::opf(), [EpubEncryption::PATH => $encryption], 'library/Drm.epub', EditorBook::OPF_PATH);
        $copy = (new EpubWorkspace($this->fixture->path('share')))->extract($epub, 1);

        $read = EpubEncryption::read($copy);

        $this->assertSame([EditorBook::CHAPTER_1 => 'http://www.w3.org/2001/04/xmlenc#aes128-cbc'], $read->getDrmEntries());
        $this->assertSame(EpubEncryption::ADOBE_FONT_OBFUSCATION, $read->getObfuscation(EditorBook::FONT));
        $this->assertNull($read->getObfuscation(EditorBook::CHAPTER_1));
    }

    public function testABrokenEncryptionFileIsAReadError(): void
    {
        $epub = $this->fixture->create(EditorBook::opf(), [EpubEncryption::PATH => '<encryption'], 'library/Broken.epub', EditorBook::OPF_PATH);
        $copy = (new EpubWorkspace($this->fixture->path('share')))->extract($epub, 1);

        $this->expectException(EpubReadException::class);
        EpubEncryption::read($copy);
    }

    public function testMediaTypesAndTextFilesFromTheExtension(): void
    {
        $this->assertSame('application/xhtml+xml', EpubTreeBuilder::guessMediaType('a/B.XHTML'));
        $this->assertSame('application/octet-stream', EpubTreeBuilder::guessMediaType('a/b.unknown'));
        $this->assertTrue(EpubTreeBuilder::isText('a/b.opf', 'application/octet-stream'));
        $this->assertTrue(EpubTreeBuilder::isText('a/b', 'text/plain'));
        $this->assertFalse(EpubTreeBuilder::isText('a/b.ttf', 'font/ttf'));
    }
}
