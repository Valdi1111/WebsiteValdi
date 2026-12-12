<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The well-formedness check of one text (README §6.9): libxml's line and column turned into the editor's (lines
 * from 1, the column in UTF-16 units of the line, as CodeMirror counts), with accented, CJK and astral characters,
 * a byte order mark and CRLF line breaks (the text being EpubText's); what is not well-formed (fatal errors,
 * namespaces, named entities with and without an external DTD) and what is only a warning; nothing loaded from
 * outside the text.
 *
 * libxml stops at the end tag that does not match: the column is the one after "</c>", where it stopped.
 */
class XmlWellFormednessCheckerTest extends TestCase
{
    private XmlWellFormednessChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new XmlWellFormednessChecker();
    }

    /**
     * @return iterable<string, array{string, int, int}> the line with the error, the line and column expected
     */
    public static function positions(): iterable
    {
        // "<b>xx</c>": the column after "</c>" is 10
        yield 'ASCII' => ['<b>xx</c>', 2, 10];
        // Each accented letter is one character (two bytes in UTF-8)
        yield 'accented letters' => ['<b>àèìòù</c>', 2, 13];
        yield 'accented attribute' => ['<b title="perché">x</c>', 2, 24];
        // Each CJK ideograph of the BMP is one character (three bytes in UTF-8), one UTF-16 unit
        yield 'CJK' => ['<b>漢字かな</c>', 2, 12];
        // Outside the BMP: one character for libxml, two UTF-16 units for the editor
        yield 'emoji' => ['<b>😀😀</c>', 2, 12];
        yield 'rare CJK ideograph' => ['<b>𠮷野家</c>', 2, 12];
        yield 'mixed before the error' => ['<p>é😀</p><!-- 漢 --><b>x</c>', 2, 29];
    }

    #[DataProvider('positions')]
    public function testTheLineAndColumnAreTheEditors(string $line, int $expectedLine, int $expectedColumn): void
    {
        $result = $this->checker->check("<a>\n" . $line . '</a>');

        $this->assertFalse($result['well_formed']);
        $this->assertCount(1, $result['problems']);
        $this->assertSame($expectedLine, $result['problems'][0]['line']);
        $this->assertSame($expectedColumn, $result['problems'][0]['column']);
        $this->assertSame('error', $result['problems'][0]['severity']);
        $this->assertStringContainsString('mismatch', $result['problems'][0]['message']);
        // What the editor's openAt() does with the column: the text before it is what precedes "</c>" and "</c>"
        $this->assertSame(mb_strlen(mb_convert_encoding($line, 'UTF-16LE', 'UTF-8'), '8bit') / 2 + 1, $expectedColumn);
    }

    public function testAByteOrderMarkOnTheFirstLineIsNotAColumn(): void
    {
        $text = EpubText::decode("\u{FEFF}<a><b>é</c></a>");

        $problem = $this->checker->check($text->text)['problems'][0];

        $this->assertSame([1, 12], [$problem['line'], $problem['column']]);
    }

    public function testCrlfLineBreaksCountOnce(): void
    {
        $text = EpubText::decode("<?xml version=\"1.0\"?>\r\n<a>\r\n<p>漢字</p>\r\n<b>x</c></a>\r\n");

        $problem = $this->checker->check($text->text)['problems'][0];

        $this->assertSame([4, 9], [$problem['line'], $problem['column']]);
    }

    public function testABomAndCrlfTogether(): void
    {
        $text = EpubText::decode("\u{FEFF}<?xml version=\"1.0\" encoding=\"utf-8\"?>\r\n<a>\r\n  <p>😀 <i>x</p>\r\n</a>");

        $problem = $this->checker->check($text->text)['problems'][0];

        // "  <p>😀 <i>x</p>": after "</p>", 17 UTF-16 units in
        $this->assertSame([3, 17], [$problem['line'], $problem['column']]);
    }

    public function testTheDeclaredEncodingDoesNotChangeTheColumns(): void
    {
        // The bytes are UTF-8 whatever the declaration says (EpubText checked them): read as Latin-1, "é" would be two
        // characters and the column 10
        $result = $this->checker->check("<?xml version=\"1.0\" encoding=\"iso-8859-1\"?>\n<a>\n<b>é</c></a>");

        $this->assertSame([3, 9], [$result['problems'][0]['line'], $result['problems'][0]['column']]);
    }

    public function testAnErrorAtTheEndIsOnTheLastLine(): void
    {
        $problem = $this->checker->check("<a>\n<b>é")['problems'][0];

        $this->assertSame(2, $problem['line']);
        $this->assertLessThanOrEqual(5, $problem['column'], 'at most one past the end of the line');
        $this->assertStringContainsString('Premature end of data', $problem['message']);
    }

    public function testOnlyTheFirstFatalErrorIsReported(): void
    {
        $result = $this->checker->check("<a>\n  <b c=d>x</b></a>");

        $this->assertCount(1, $result['problems']);
        $this->assertSame([2, 8], [$result['problems'][0]['line'], $result['problems'][0]['column']]);
    }

    public function testAWellFormedFileHasNoProblem(): void
    {
        $this->assertSame(['well_formed' => true, 'problems' => []], $this->checker->check(EditorBook::chapter('Café 漢字 😀')));
    }

    public function testAnEmptyFileIsNotWellFormed(): void
    {
        foreach (['', " \n "] as $text) {
            $result = $this->checker->check($text);
            $this->assertFalse($result['well_formed']);
            $this->assertSame(1, $result['problems'][0]['line']);
        }
    }

    /**
     * libxml's depth limit without LIBXML_PARSEHUGE (which would also lift its guard against entity amplification):
     * a file nested deeper than 256 levels is not well-formed for the check (README §9).
     */
    public function testNestingDeeperThanLibxmlsLimitIsNotWellFormed(): void
    {
        $this->assertTrue($this->checker->check(str_repeat('<a>', 200) . str_repeat('</a>', 200))['well_formed']);

        $result = $this->checker->check(str_repeat('<a>', 300) . str_repeat('</a>', 300));

        $this->assertFalse($result['well_formed']);
        $this->assertStringContainsString('Excessive depth in document: 256', $result['problems'][0]['message']);
    }

    public function testAnUndeclaredPrefixIsNotWellFormed(): void
    {
        // libxml builds the document, but the readers' XML parsers refuse it
        $result = $this->checker->check('<html xmlns="http://www.w3.org/1999/xhtml"><body><section epub:type="chapter">x</section></body></html>');

        $this->assertFalse($result['well_formed']);
        $this->assertSame('error', $result['problems'][0]['severity']);
        $this->assertStringContainsString('epub', $result['problems'][0]['message']);
    }

    public function testAWarningLeavesTheFileWellFormed(): void
    {
        $result = $this->checker->check('<a xmlns="relative">x</a>');

        $this->assertTrue($result['well_formed']);
        $this->assertSame('warning', $result['problems'][0]['severity']);
    }

    public function testNamedEntitiesNeedTheXhtmlDtdOfEpub2(): void
    {
        $epub2 = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
            . "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\" \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\n"
            . "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>t</title></head><body><p>a&nbsp;b&mdash;c&eacute;&hellip;</p></body></html>";
        $epub3 = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!DOCTYPE html>\n"
            . "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>t</title></head><body><p>a&nbsp;b</p></body></html>";

        $this->assertSame(['well_formed' => true, 'problems' => []], $this->checker->check($epub2), 'XHTML entities with the XHTML 1.1 DOCTYPE');

        $result = $this->checker->check($epub3);
        $this->assertFalse($result['well_formed'], 'XML does not know &nbsp; without a DTD that declares it');
        $this->assertSame([3, 89], [$result['problems'][0]['line'], $result['problems'][0]['column']]);
        $this->assertStringContainsString("'nbsp'", $result['problems'][0]['message']);

        $unknown = $this->checker->check(str_replace('&hellip;', '&notanentity;', $epub2));
        $this->assertFalse($unknown['well_formed'], 'a name XHTML does not declare either');
        $this->assertStringContainsString("'notanentity'", $unknown['problems'][0]['message']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherDoctypes(): iterable
    {
        yield 'EPUB 3 legacy-compat' => ['<!DOCTYPE html SYSTEM "about:legacy-compat">'];
        yield 'NCX' => ['<!DOCTYPE ncx PUBLIC "-//NISO//DTD ncx 2005-1//EN" "http://www.daisy.org/z3986/2005/ncx-2005-1.dtd">'];
        yield 'SVG' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'];
        yield 'XHTML only in a comment' => ['<!-- <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "x"> --><!DOCTYPE html SYSTEM "x.dtd">'];
    }

    #[DataProvider('otherDoctypes')]
    public function testOnlyAnXhtmlDoctypeBringsXhtmlEntities(string $doctype): void
    {
        $result = $this->checker->check($doctype . "\n<root><p>a&nbsp;b</p></root>");

        $this->assertFalse($result['well_formed'], 'an external DTD that is not XHTML\'s: the browsers do not know &nbsp; there');
        $this->assertSame(2, $result['problems'][0]['line']);
        $this->assertStringContainsString("'nbsp'", $result['problems'][0]['message']);
        $this->assertStringContainsString('XHTML DOCTYPE', $result['problems'][0]['message']);
    }

    public function testXhtml10AndMathmlDoctypesBringXhtmlEntities(): void
    {
        foreach ([
            '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">',
            "<?xml version='1.0'?>\n<!-- note -->\n<!DOCTYPE html PUBLIC '-//W3C//DTD XHTML 1.1 plus MathML 2.0//EN' 'http://www.w3.org/Math/DTD/mathml2/xhtml-math11-f.dtd'>",
        ] as $doctype) {
            $this->assertSame(['well_formed' => true, 'problems' => []], $this->checker->check($doctype . "\n<html><p>a&nbsp;&copy;b</p></html>"), $doctype);
        }
    }

    /**
     * libxml 2.9 (Ubuntu 24.04) reports an undeclared entity in a file with an external DTD as an error, newer
     * versions (Ubuntu 26.04) as a warning: the checker judges it the same on both. The errors of the newer versions
     * are made here from the ones of the libxml at hand.
     */
    public function testUndeclaredEntitiesAreJudgedTheSameWhenLibxmlCallsThemWarnings(): void
    {
        $checker = new class extends XmlWellFormednessChecker {
            protected function parse(string $text): array
            {
                return array_map(static function (\LibXMLError $error): \LibXMLError {
                    if ($error->code === 27) {
                        $error->level = LIBXML_ERR_WARNING;
                    }

                    return $error;
                }, parent::parse($text));
            }
        };
        $epub2 = "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\" \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\n"
            . '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>t</title></head><body><p>a&nbsp;b&mdash;c</p></body></html>';

        $this->assertSame(['well_formed' => true, 'problems' => []], $checker->check($epub2));

        $unknown = $checker->check(str_replace('&mdash;', '&notanentity;', $epub2));
        $this->assertFalse($unknown['well_formed']);
        $this->assertSame('error', $unknown['problems'][0]['severity']);
        $this->assertStringContainsString("'notanentity'", $unknown['problems'][0]['message']);

        $ncx = $checker->check('<!DOCTYPE ncx PUBLIC "-//NISO//DTD ncx 2005-1//EN" "http://www.daisy.org/z3986/2005/ncx-2005-1.dtd">' . "\n<ncx>a&nbsp;b</ncx>");
        $this->assertFalse($ncx['well_formed']);
        $this->assertSame('error', $ncx['problems'][0]['severity']);
        $this->assertStringContainsString('XHTML DOCTYPE', $ncx['problems'][0]['message']);
    }

    public function testNothingIsLoadedFromOutsideTheText(): void
    {
        $secret = tempnam(sys_get_temp_dir(), 'books-xxe-');
        file_put_contents($secret, 'SECRET');
        $internalErrors = libxml_use_internal_errors(false);
        try {
            $result = $this->checker->check(sprintf('<!DOCTYPE a [<!ENTITY x SYSTEM "file://%s">]><a>&x;</a>', $secret));
            $this->assertTrue($result['well_formed']);
            $this->assertStringNotContainsString('SECRET', json_encode($result));
            $this->assertFalse(libxml_use_internal_errors(), 'libxml\'s settings are left as they were');
            $this->assertNull(libxml_get_external_entity_loader());
        } finally {
            libxml_use_internal_errors($internalErrors);
            unlink($secret);
        }
    }

    public function testWhichFilesAreXmlAndWhichAreXhtml(): void
    {
        $package = new EpubPackage('OEBPS/content.opf', '3.0', 'uid', new \DOMDocument(), new \DOMXPath(new \DOMDocument()), null, [
            'x' => ['id' => 'x', 'href' => 'page', 'path' => 'OEBPS/page', 'media_type' => 'application/xhtml+xml', 'properties' => []],
            'm' => ['id' => 'm', 'href' => 'data.json', 'path' => 'OEBPS/data.json', 'media_type' => 'application/ld+json', 'properties' => []],
        ], []);

        foreach (['OEBPS/a.xhtml', 'OEBPS/a.html', 'OEBPS/a.htm', 'OEBPS/content.opf', 'OEBPS/toc.ncx', 'OEBPS/i.svg', 'OEBPS/o.smil', 'META-INF/container.xml', 'OEBPS/page'] as $name) {
            $this->assertTrue(XmlWellFormednessChecker::isXmlEntry($name, $package), $name);
        }
        foreach (['mimetype', 'OEBPS/style.css', 'OEBPS/a.js', 'OEBPS/notes.txt', 'OEBPS/cover.png', 'OEBPS/data.json'] as $name) {
            $this->assertFalse(XmlWellFormednessChecker::isXmlEntry($name, $package), $name);
        }
        foreach (['OEBPS/a.xhtml', 'OEBPS/a.HTML', 'OEBPS/page'] as $name) {
            $this->assertTrue(XmlWellFormednessChecker::isXhtmlEntry($name, $package), $name);
        }
        foreach (['OEBPS/content.opf', 'OEBPS/toc.ncx', 'OEBPS/i.svg', 'META-INF/container.xml'] as $name) {
            $this->assertFalse(XmlWellFormednessChecker::isXhtmlEntry($name, $package), $name);
        }
    }
}
