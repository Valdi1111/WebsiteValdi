<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Service\Editor\XhtmlMender;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use PHPUnit\Framework\TestCase;

/**
 * Mend on one text (README §6.9): what HTML's parser repairs, and what a book's XHTML keeps through it (the XML
 * declaration, EPUB 3's and EPUB 2's DOCTYPEs, xmlns and xmlns:epub, epub:type, inline SVG with xlink:href, MathML,
 * "<br/>", the source of <style>, the white space around <head> and </body>), what happens to entities, and the
 * self-closing tags and CDATA sections HTML would read otherwise. Every result is checked to be well-formed.
 */
class XhtmlMenderTest extends TestCase
{
    private XmlWellFormednessChecker $checker;
    private XhtmlMender $mender;

    protected function setUp(): void
    {
        $this->checker = new XmlWellFormednessChecker();
        $this->mender = new XhtmlMender($this->checker);
    }

    public function testAnEpub3PageKeepsWhatXhtmlNeeds(): void
    {
        $page = <<<'XHTML'
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="en" lang="en">
            <head>
              <title>Chapter</title>
              <link rel="stylesheet" type="text/css" href="../Styles/style.css"/>
              <style type="text/css">
                p > span { color: red; }
                a[href^="x&amp;y"]::after { content: "&gt;"; }
              </style>
            </head>
            <body epub:type="bodymatter">
              <section epub:type="chapter" id="c1">
                <h1>One<br/>Two</h1>
                <p>Unclosed paragraph
                <p><math xmlns="http://www.w3.org/1998/Math/MathML"><mi>x</mi><mo>=</mo><mfrac><mn>1</mn><mn>2</mn></mfrac></math></p>
                <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 600 800" preserveAspectRatio="xMidYMid meet"><image width="600" height="800" xlink:href="../Images/cover.jpg"/></svg>
              </section>
            </body>
            </html>

            XHTML;

        $mended = $this->mender->mend($page);

        $this->assertWellFormed($mended);
        $expected = str_replace(
            "<p>Unclosed paragraph\n    <p>",
            "<p>Unclosed paragraph\n    </p><p>",
            $page,
        );
        $this->assertSame($expected, $mended, 'only the paragraph is closed: everything else comes out as it went in');

        $document = \Dom\XMLDocument::createFromString($mended);
        $this->assertSame('http://www.w3.org/1999/xhtml', $document->documentElement->namespaceURI);
        $section = $document->getElementsByTagName('section')->item(0);
        $this->assertSame('chapter', $section->getAttributeNS('http://www.idpf.org/2007/ops', 'type'));
        $this->assertSame('http://www.w3.org/2000/svg', $document->getElementsByTagName('svg')->item(0)->namespaceURI);
        $this->assertSame('../Images/cover.jpg', $document->getElementsByTagName('image')->item(0)->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
        $this->assertSame('http://www.w3.org/1998/Math/MathML', $document->getElementsByTagName('math')->item(0)->namespaceURI);
        $this->assertStringContainsString('a[href^="x&y"]::after { content: ">"; }', $document->getElementsByTagName('style')->item(0)->textContent);
    }

    public function testAnEpub2PageKeepsItsDoctypeAndGetsTheEpubPrefix(): void
    {
        $page = <<<'XHTML'
            <?xml version="1.0" encoding="UTF-8" standalone="no" ?>
            <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN"
              "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">

            <html xmlns="http://www.w3.org/1999/xhtml">
            <head>
            <title/>
            <script type="text/javascript" src="../Misc/a.js"/>
            </head>

            <body>
            <div class="chapter" epub:type="chapter">
            <p>Some&nbsp;text with <b>bold <i>italic</b></i> &mdash; caf&eacute; &amp; &#233;.</p>
            <hr/>
            <P CLASS=x>Upper</P>
            </div>
            </body>
            </html>
            XHTML;

        $mended = $this->mender->mend($page);

        $this->assertWellFormed($mended);
        $this->assertStringStartsWith(<<<'XHTML'
            <?xml version="1.0" encoding="UTF-8" standalone="no" ?>
            <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN"
              "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">

            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops">
            <head>
            <title></title>
            <script type="text/javascript" src="../Misc/a.js"></script>
            </head>
            XHTML, $mended, '"<title/>" and "<script/>" would have swallowed the rest of the page');
        $this->assertStringContainsString('<p>Some&#160;text with <b>bold <i>italic</i></b> — café &amp; é.</p>', $mended, 'a no-break space as "&#160;", other entities as their characters, "&amp;" kept');
        $this->assertStringContainsString("<hr/>\n<p class=\"x\">Upper</p>", $mended);
        $this->assertStringEndsWith("</div>\n</body>\n</html>", $mended);
    }

    public function testACalibrePageComesBackAsItWasButWhereItIsRepaired(): void
    {
        $lines = [
            "<?xml version='1.0' encoding='utf-8'?>",
            '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">',
            '',
            '<html xmlns="http://www.w3.org/1999/xhtml">',
            '<head>',
            '<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />',
            '<title>Unknown</title>',
            '<link href="../Styles/stylesheet.css" rel="stylesheet" type="text/css" />',
            '</head>',
            '',
            '<body class="calibre">',
        ];
        for ($i = 0; $i < 200; ++$i) {
            $lines[] = "<p class=\"calibre2\">Line&nbsp;{$i} &#8212; a > b &#xE9;<br class=\"calibre1\" />more\u{A0}text &mdash;</p>";
        }
        $lines[] = '</body>';
        $lines[] = '</html>';
        $lines[] = '';
        // Two errors: a bare "&", a <br> not closed
        $lines[60] = '<p class="calibre2">Fish & chips</p>';
        $lines[140] = '<p class="calibre2">One<br class="calibre1">two</p>';
        $page = implode("\n", $lines);

        $mended = explode("\n", $this->mender->mend($page));

        $this->assertWellFormed(implode("\n", $mended));
        $this->assertSame('<p class="calibre2">Fish &amp; chips</p>', $mended[60]);
        $this->assertSame('<p class="calibre2">One<br class="calibre1"/>two</p>', $mended[140]);
        $expected = $lines;
        $expected[60] = $mended[60];
        $expected[140] = $mended[140];
        $this->assertSame($expected, $mended, '" />", "&nbsp;", character references, a raw ">" and U+00A0 as they were');
    }

    public function testWithoutAnXhtmlDoctypeNamedEntitiesBecomeReferences(): void
    {
        $page = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!DOCTYPE html>\n<html xmlns=\"http://www.w3.org/1999/xhtml\">\n<head>\n"
            . "<link href=\"style.css\" rel=\"stylesheet\" type=\"text/css\" />\n</head>\n<body>\n"
            . "<p>a&nbsp;b &#160; c\u{A0}d<br />e</p>\n<p>f&nbsp;g</p>\n</body>\n</html>\n";

        $mended = $this->mender->mend($page);

        $this->assertWellFormed($mended);
        $this->assertSame(
            str_replace(["<p>a&nbsp;b &#160; c\u{A0}d<br />e</p>", '<p>f&nbsp;g</p>'], ['<p>a&#160;b &#160; c&#160;d<br/>e</p>', '<p>f&#160;g</p>'], $page),
            $mended,
            'XML does not know &nbsp; under <!DOCTYPE html>: those lines are written again, the others are kept',
        );
    }

    public function testSelfClosingElementsThatAreNotVoidStayEmpty(): void
    {
        $mended = $this->mender->mend("<html><body><p>Page <a id=\"page5\"/> five<br>\n<span class='x'/></p><div/>end</body></html>");

        $this->assertWellFormed($mended);
        $this->assertSame(
            "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head></head><body><p>Page <a id=\"page5\"></a> five<br/>\n<span class=\"x\"></span></p><div></div>end</body></html>",
            $mended,
        );
    }

    public function testStyleSourceIsKeptWhenItIsValidXmlText(): void
    {
        $page = "<html><head><style>/*<![CDATA[*/ p > a, q { content: \"<\"; } /*]]>*/</style>\n"
            . "<style>a &gt; b { }</style></head><body><p>x</body></html>";

        $mended = $this->mender->mend($page);

        $this->assertWellFormed($mended);
        $this->assertStringContainsString('<style>/*<![CDATA[*/ p > a, q { content: "<"; } /*]]>*/</style>', $mended);
        $this->assertStringContainsString('<style>a &gt; b { }</style>', $mended);
    }

    public function testStyleSourceThatIsNotXmlIsEscaped(): void
    {
        $mended = $this->mender->mend('<html><head><style>a[href^="x&y"] > b { }</style></head><body><p>x</body></html>');

        $this->assertWellFormed($mended);
        $this->assertStringContainsString('<style>a[href^="x&amp;y"] > b { }</style>', $mended);
        $this->assertSame('a[href^="x&y"] > b { }', \Dom\XMLDocument::createFromString($mended)->getElementsByTagName('style')->item(0)->textContent);
    }

    public function testCdataSectionsAndBareCharactersBecomeText(): void
    {
        $mended = $this->mender->mend('<html><body><p>a <![CDATA[x < y & z]]> b & c < d</p></body></html>');

        $this->assertWellFormed($mended);
        $this->assertStringContainsString('<p>a x &lt; y &amp; z b &amp; c &lt; d</p>', $mended);
    }

    public function testASvgWithoutItsXlinkDeclarationGetsOne(): void
    {
        $mended = $this->mender->mend('<html xmlns="http://www.w3.org/1999/xhtml"><body><svg xmlns="http://www.w3.org/2000/svg"><image xlink:href="a.png"/></svg></body></html>');

        $this->assertWellFormed($mended);
        $image = \Dom\XMLDocument::createFromString($mended)->getElementsByTagName('image')->item(0);
        $this->assertSame('a.png', $image->getAttributeNS('http://www.w3.org/1999/xlink', 'href'));
    }

    public function testCommentsAndControlCharactersAreMadeXml(): void
    {
        $mended = $this->mender->mend("<html><body><!-- a -- b --><p>x\x0By\x01</p><!--end---></body></html>");

        $this->assertWellFormed($mended);
        $this->assertStringContainsString('<!-- a - - b --><p>xy</p><!--end- -->', $mended);
    }

    public function testABrokenPrologIsRebuilt(): void
    {
        $mended = $this->mender->mend("<?xml version=\"1.0\" encoding=\"utf-8\">\n<!doctype html>\n<!-- note -->\n<html><body><p>x</body></html>");

        $this->assertWellFormed($mended);
        $this->assertStringStartsWith("<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!DOCTYPE html>\n<!-- note -->\n<html xmlns=\"http://www.w3.org/1999/xhtml\">", $mended);
    }

    public function testTheDeclaredEncodingBecomesUtf8(): void
    {
        $mended = $this->mender->mend("<?xml version='1.0' encoding='iso-8859-1'?>\n<html><body><p>caf&eacute;</body></html>");

        $this->assertWellFormed($mended);
        $this->assertStringStartsWith("<?xml version='1.0' encoding='utf-8'?>\n<html", $mended);
        $this->assertStringContainsString('café', $mended);
    }

    public function testAFragmentGetsItsHtmlHeadAndBody(): void
    {
        $mended = $this->mender->mend("<p>One<br>\n<p>Two");

        $this->assertWellFormed($mended);
        $this->assertSame("<html xmlns=\"http://www.w3.org/1999/xhtml\"><head></head><body><p>One<br/>\n</p><p>Two</p></body></html>", $mended);
    }

    public function testAnInlineElementLeftOpenGoesOnAsInABrowser(): void
    {
        // HTML's rules, not a guess at what was meant: the "<i>" that "</p>" left open is opened again for what
        // follows, as a browser shows it (the diff shows it too)
        $mended = $this->mender->mend("<html><body><p>a <i>b</p>\n<p>c</p></body></html>");

        $this->assertWellFormed($mended);
        $this->assertSame("<html xmlns=\"http://www.w3.org/1999/xhtml\"><head></head><body><p>a <i>b</i></p><i>\n<p>c</p></i></body></html>", $mended);
    }

    public function testPrefixedElementsAreRefused(): void
    {
        $svg = '<html xmlns="http://www.w3.org/1999/xhtml"><body><p>x<br><svg:svg xmlns:svg="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/></p></body></html>';
        $math = '<html><body><p><m:math xmlns:m="http://www.w3.org/1998/Math/MathML"><m:mi>x</m:mi></m:math></body></html>';

        $this->assertStringContainsString('<svg:svg', (string) $this->mender->unsupported($svg));
        $this->assertStringContainsString('<m:math', (string) $this->mender->unsupported($math));
        $this->assertNull($this->mender->unsupported('<html><body><epub:switch id="s"><epub:default><p>x</epub:default></epub:switch></body></html>'));
        $this->assertNull($this->mender->unsupported('<html><body><p xml:lang="en" epub:type="x">a: b<br></body></html>'));
        // What it would do: still well-formed, but the SVG broken
        $this->assertStringContainsString('viewbox=', $this->mender->mend($svg));
    }

    public function testAnUnknownPrefixIsNotRepaired(): void
    {
        $mended = $this->mender->mend('<html><body><p ibooks:x="y">x</body></html>');

        $this->assertFalse($this->checker->check($mended)['well_formed'], 'the caller checks the result again and leaves the file');
    }

    /**
     * What is valid XML but HTML reads otherwise, on lines Mend has nothing to repair: "</br>" is a second <br> for
     * HTML, a processing instruction a comment, the line break after <pre> and <textarea> is dropped, and a <tr> or
     * a <col> directly in a <table> gets a <tbody> or a <colgroup>.
     */
    public function testValidMarkupElsewhereInTheFileComesOutAsItWent(): void
    {
        $page = <<<'XHTML'
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml">
            <head>
              <title>Chapter</title>
            </head>
            <body>
              <p>a<br></br>b<BR class="x"></BR>c</p>
              <p><img src="a.png" alt=""></img></p>
              <hr></hr>
              <?dp n="12" folio="3" ?>
              <pre>
            code</pre>
              <textarea>
            text</textarea>
              <table>
                <col width="1"/>
                <tr><td>a</td></tr>
              </table>
              <p>Unclosed paragraph
              <p>End</p>
            </body>
            </html>

            XHTML;

        $mended = $this->mender->mend($page);

        $this->assertWellFormed($mended);
        $this->assertSame(
            str_replace(
                ['<br></br>b<BR class="x"></BR>', '<img src="a.png" alt=""></img>', '<hr></hr>', "Unclosed paragraph\n  <p>"],
                ['<br/>b<br class="x"/>', '<img src="a.png" alt=""/>', '<hr/>', "Unclosed paragraph\n  </p><p>"],
                $page,
            ),
            $mended,
        );
    }

    public function testATbodyOfTheFileIsKept(): void
    {
        $mended = $this->mender->mend("<html><body><table><tbody><tr><td>a</td></tr></tbody></table>\n<p>open</body></html>");

        $this->assertWellFormed($mended);
        $this->assertSame("<html xmlns=\"http://www.w3.org/1999/xhtml\"><head></head><body><table><tbody><tr><td>a</td></tr></tbody></table>\n<p>open</p></body></html>", $mended);
    }

    /**
     * Only a processing instruction HTML made a comment of comes back: one that is not XML (no "?" before ">", the
     * "xml" target) stays a comment, and in <title>, <textarea> or an attribute value it was text for HTML.
     */
    public function testProcessingInstructionsComeBackWithoutAPlaceholderLeft(): void
    {
        $mended = $this->mender->mend(
            "<html><head><title>a<?pi x?>b</title><?pi head?></head>\n"
            . "<body><p title=\"<?pi y?>\">c<?pi z?></p><textarea><?pi t?></textarea><?dp n=\"1\"><?xml version=\"1.0\"?>\n"
            . "<svg xmlns=\"http://www.w3.org/2000/svg\"><?pi svg?></svg><p>open</body></html>",
        );

        $this->assertWellFormed($mended);
        $this->assertSame(
            "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>a&lt;?pi x?&gt;b</title><?pi head?></head>\n"
            . "<body><p title=\"&lt;?pi y?&gt;\">c<?pi z?></p><textarea>&lt;?pi t?&gt;</textarea><!--?dp n=\"1\"--><!--?xml version=\"1.0\"?-->\n"
            . "<svg xmlns=\"http://www.w3.org/2000/svg\"><?pi svg?></svg><p>open</p></body></html>",
            $mended,
        );
    }

    /**
     * "<b" followed by thousands of attributes exhausts PCRE's JIT stack in the preparation: it is made again
     * without JIT, and the "<a/>" before it is still expanded (parsed unprepared, the rest of the page would end up
     * inside the <a>).
     */
    public function testATextPastPcreJitStackIsPreparedWithoutJit(): void
    {
        $page = "<html><body><p><a id=\"x\"/>after</p>\n<p><b " . implode(' ', array_fill(0, 8000, 'word')) . ">bold</b></p></body></html>";

        $this->assertNull($this->mender->unsupported($page));
        $this->assertSame("<html xmlns=\"http://www.w3.org/1999/xhtml\"><head></head><body><p><a id=\"x\"></a>after</p>\n<p><b word=\"\">bold</b></p></body></html>", $this->mender->mend($page));
    }

    public function testATextPcreStopsOnIsRefused(): void
    {
        $page = "<html><body><p><a id=\"x\"/>after</p>\n<p><b " . implode(' ', array_fill(0, 8000, 'word')) . ">bold</b></p></body></html>";
        $limit = (string) ini_get('pcre.recursion_limit');
        // Without JIT too, PCRE stops on it
        ini_set('pcre.recursion_limit', '100');
        try {
            $this->assertSame('Mend cannot read this file: PCRE stopped on it (Recursion limit exhausted).', $this->mender->unsupported($page));
            $this->assertSame($page, $this->mender->mend($page), 'never parsed unprepared: the check that follows refuses it');
        } finally {
            ini_set('pcre.recursion_limit', $limit);
        }
    }

    /**
     * Tens of thousands of nested elements exhaust PHP's stack in the serializer ("Maximum call stack size
     * reached", here from about 30 000; it depends on the stack's size): no error comes out of Mend, and its text is
     * one the check that follows refuses (libxml stops at a depth of 256 anyway).
     */
    public function testNestingTooDeepForTheSerializerIsNotAnError(): void
    {
        $page = '<html><body>' . str_repeat('<div>', 40000) . 'x</body></html>';

        $result = $this->checker->check($this->mender->mend($page));

        $this->assertFalse($result['well_formed']);
        $this->assertStringContainsString('Excessive depth in document: 256', $result['problems'][0]['message']);
    }

    private function assertWellFormed(string $text): void
    {
        $result = $this->checker->check($text);
        $this->assertTrue($result['well_formed'], json_encode($result['problems']) . "\n" . $text);
        $this->assertSame([], $result['problems']);
    }
}
