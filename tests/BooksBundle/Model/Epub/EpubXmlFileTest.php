<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\Epub\EpubXmlFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * XML files changed on the server: written only when the document changed, with the declaration, byte order mark,
 * line breaks and final line break of the file; refused when not UTF-8 or not well-formed. And the hrefs written
 * into them (EpubPackage::relativeHref()).
 */
class EpubXmlFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/epub-xml-file-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testAFileLoadedAndNotChangedIsNotWritten(): void
    {
        $original = "<?xml version='1.0' encoding='utf-8'?>\n<package xmlns=\"http://www.idpf.org/2007/opf\" version='3.0'>\n  <manifest>\n    <item id='a' href='a.xhtml' />\n  </manifest>\n</package>\n";
        $copy = $this->copyWith('content.opf', $original);

        $file = EpubXmlFile::load($copy, 'content.opf');

        $this->assertFalse($file->isChanged());
        $this->assertFalse($file->save($copy));
        $this->assertSame($original, file_get_contents($this->dir . '/content.opf'));
        $this->assertSame([], $copy->getWrittenNames());
    }

    public function testAChangedFileKeepsItsDeclarationBomLineBreaksAndCharacters(): void
    {
        $original = "\u{FEFF}<?xml version='1.0' encoding='utf-8' standalone='no'?>\r\n<package xmlns=\"http://www.idpf.org/2007/opf\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\r\n  <metadata><dc:title>Été 日本</dc:title></metadata>\r\n</package>\r\n";
        $copy = $this->copyWith('content.opf', $original);

        $file = EpubXmlFile::load($copy, 'content.opf');
        $title = $file->xpath->query('//dc:title')->item(0);
        $title->textContent = 'Hiver 日本';

        $this->assertTrue($file->save($copy));
        $this->assertSame(
            "\u{FEFF}<?xml version='1.0' encoding='utf-8' standalone='no'?>\r\n<package xmlns=\"http://www.idpf.org/2007/opf\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\r\n  <metadata><dc:title>Hiver 日本</dc:title></metadata>\r\n</package>\r\n",
            file_get_contents($this->dir . '/content.opf'),
        );
        $this->assertSame(['content.opf'], $copy->getWrittenNames());
    }

    public function testTheDoctypeAndCommentsOfAPageStay(): void
    {
        $original = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE html>\n<!-- made by hand -->\n<html xmlns=\"http://www.w3.org/1999/xhtml\" xmlns:epub=\"http://www.idpf.org/2007/ops\"><body><nav epub:type=\"toc\"><ol><li><a href=\"a.xhtml\">A</a></li></ol></nav></body></html>\n";
        $copy = $this->copyWith('nav.xhtml', $original);

        $file = EpubXmlFile::load($copy, 'nav.xhtml');
        $this->assertFalse($file->save($copy), 'nothing changed');
        $file->xpath->query('//html:a')->item(0)->setAttribute('href', 'b.xhtml');
        $file->save($copy);

        $this->assertSame(str_replace('a.xhtml', 'b.xhtml', $original), file_get_contents($this->dir . '/nav.xhtml'));
    }

    public function testAChangeRewritesOnlyItsOwnLines(): void
    {
        // As Sigil and Calibre write it: " />", a character reference. DOM writes "/>" and the character
        $original = "<?xml version=\"1.0\" encoding=\"utf-8\" standalone=\"no\"?>\n<package xmlns=\"http://www.idpf.org/2007/opf\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" version=\"2.0\">\n  <metadata>\n    <dc:title>Caf&#233;</dc:title>\n    <meta content=\"cover\" name=\"cover\" />\n  </metadata>\n  <manifest>\n    <item href=\"Text/a.xhtml\" id=\"a\" media-type=\"application/xhtml+xml\" />\n    <item href=\"Text/b.xhtml\" id=\"b\" media-type=\"application/xhtml+xml\" />\n  </manifest>\n  <spine>\n    <itemref idref=\"a\" />\n  </spine>\n</package>\n";
        $copy = $this->copyWith('content.opf', $original);

        $file = EpubXmlFile::load($copy, 'content.opf');
        $file->xpath->query('//opf:itemref')->item(0)->setAttribute('linear', 'no');
        $manifest = $file->xpath->query('//opf:manifest')->item(0);
        $item = $file->document->createElementNS(EpubXmlFile::NS_OPF, 'item');
        $item->setAttribute('id', 'c');
        $item->setAttribute('href', 'Text/c.xhtml');
        $manifest->appendChild($file->document->createTextNode('  '));
        $manifest->appendChild($item);
        $manifest->appendChild($file->document->createTextNode("\n  "));
        $this->assertTrue($file->save($copy));

        // The new and changed lines as DOM writes them, every other line as it was
        $this->assertSame(str_replace(
            ["<itemref idref=\"a\" />", "id=\"b\" media-type=\"application/xhtml+xml\" />\n"],
            ["<itemref idref=\"a\" linear=\"no\"/>", "id=\"b\" media-type=\"application/xhtml+xml\" />\n    <item id=\"c\" href=\"Text/c.xhtml\"/>\n"],
            $original,
        ), file_get_contents($this->dir . '/content.opf'));
    }

    public function testAFileWithoutDeclarationGetsNone(): void
    {
        $copy = $this->copyWith('toc.ncx', '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap/></ncx>');

        $file = EpubXmlFile::load($copy, 'toc.ncx');
        $file->xpath->query('//ncx:navMap')->item(0)->setAttribute('id', 'map');
        $file->save($copy);

        $this->assertSame('<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/"><navMap id="map"/></ncx>', file_get_contents($this->dir . '/toc.ncx'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherEncodings(): iterable
    {
        yield 'ISO-8859-1' => ['ISO-8859-1'];
        yield 'windows-1252' => ['windows-1252'];
        yield 'US-ASCII' => ['us-ascii'];
    }

    /**
     * The bytes are UTF-8 whatever the declaration says (EpubText checked them): they are read as UTF-8, and a file
     * written gets "utf-8" in its declaration, so what was written reads back.
     */
    #[DataProvider('otherEncodings')]
    public function testAFileDeclaringAnotherEncodingIsReadAndWrittenAsUtf8(string $encoding): void
    {
        $original = "<?xml version=\"1.0\" encoding=\"{$encoding}\"?>\n<package xmlns=\"http://www.idpf.org/2007/opf\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\n  <metadata><dc:title>Old</dc:title></metadata>\n</package>\n";
        $copy = $this->copyWith('content.opf', $original);

        $file = EpubXmlFile::load($copy, 'content.opf');
        $this->assertFalse($file->save($copy), 'unchanged: not written, the declaration stays as it was');
        $this->assertSame($original, file_get_contents($this->dir . '/content.opf'));

        $file->xpath->query('//dc:title')->item(0)->textContent = 'Élan — 日本';
        $this->assertTrue($file->save($copy));

        $written = (string) file_get_contents($this->dir . '/content.opf');
        $this->assertSame(str_replace([$encoding, 'Old'], ['utf-8', 'Élan — 日本'], $original), $written);
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($written));
        $this->assertSame('Élan — 日本', $document->getElementsByTagNameNS(EpubXmlFile::NS_DC, 'title')->item(0)->textContent);
    }

    public function testUtf8BytesUnderAnotherDeclarationSurviveAChangeElsewhere(): void
    {
        $original = "<?xml version='1.0' encoding='iso-8859-1'?>\n<package xmlns=\"http://www.idpf.org/2007/opf\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\n  <metadata><dc:title>Été</dc:title><dc:language>fr</dc:language></metadata>\n</package>\n";
        $copy = $this->copyWith('content.opf', $original);

        $file = EpubXmlFile::load($copy, 'content.opf');
        $this->assertSame('Été', $file->xpath->query('//dc:title')->item(0)->textContent);
        $file->xpath->query('//dc:language')->item(0)->textContent = 'it';
        $file->save($copy);

        $this->assertSame(
            str_replace(['iso-8859-1', '>fr<'], ['utf-8', '>it<'], $original),
            file_get_contents($this->dir . '/content.opf'),
        );
    }

    public function testAFileThatIsNotWellFormedIsRefused(): void
    {
        $copy = $this->copyWith('a.xhtml', '<html><body><p>open</body></html>');

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('"a.xhtml" is not well-formed XML');
        EpubXmlFile::load($copy, 'a.xhtml');
    }

    public function testAFileThatIsNotUtf8IsRefused(): void
    {
        $copy = $this->copyWith('a.xhtml', "<p>caf\xE9</p>");

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('not UTF-8');
        EpubXmlFile::load($copy, 'a.xhtml');
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hrefs(): iterable
    {
        yield 'same folder' => ['OEBPS/Text', 'OEBPS/Text/b.xhtml', 'b.xhtml'];
        yield 'sibling folder' => ['OEBPS/Text', 'OEBPS/Images/cover.png', '../Images/cover.png'];
        yield 'from the package document' => ['OEBPS', 'OEBPS/Text/b.xhtml', 'Text/b.xhtml'];
        yield 'from the root' => ['', 'OEBPS/content.opf', 'OEBPS/content.opf'];
        yield 'to the root' => ['OEBPS/Text', 'cover.xhtml', '../../cover.xhtml'];
        yield 'spaces and accents' => ['OEBPS/Text', 'OEBPS/Text/Chapter ü 3.xhtml', 'Chapter%20%C3%BC%203.xhtml'];
        yield 'characters a path keeps' => ['', "a(1)+b's,c.xhtml", "a(1)+b's,c.xhtml"];
        yield 'a "#" in a name' => ['', 'a#1.xhtml', 'a%231.xhtml'];
        yield 'same name as a folder' => ['OEBPS/Text', 'OEBPS/Text.xhtml', '../Text.xhtml'];
        // A colon in the first segment would read as a URL scheme ("ch:" like "mailto:"): "./" keeps it a path
        yield 'a colon in a name' => ['OEBPS/Text', 'OEBPS/Text/ch:1.xhtml', './ch:1.xhtml'];
        yield 'a colon in a folder' => ['OEBPS', 'OEBPS/a:b/c.xhtml', './a:b/c.xhtml'];
        yield 'a colon from the root' => ['', 'a:b.xhtml', './a:b.xhtml'];
        yield 'a colon after ".."' => ['OEBPS/Text', 'OEBPS/x:y/z.xhtml', '../x:y/z.xhtml'];
        yield 'a colon in a later segment' => ['OEBPS', 'OEBPS/Text/ch:1.xhtml', 'Text/ch:1.xhtml'];
    }

    #[DataProvider('hrefs')]
    public function testRelativeHrefIsTheInverseOfResolveHref(string $fromDir, string $toPath, string $href): void
    {
        $this->assertSame($href, EpubPackage::relativeHref($fromDir, $toPath));
        $this->assertSame($toPath, EpubPackage::resolveHref($fromDir, $href));
    }

    private function copyWith(string $name, string $content): EpubWorkingCopy
    {
        file_put_contents($this->dir . '/' . $name, $content);

        return new EpubWorkingCopy($this->dir, [['name' => $name, 'sha1' => sha1($content), 'size' => strlen($content)]]);
    }
}
