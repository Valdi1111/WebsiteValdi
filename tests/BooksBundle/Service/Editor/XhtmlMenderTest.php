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

    public function testAnUnknownPrefixIsNotRepaired(): void
    {
        $mended = $this->mender->mend('<html><body><p ibooks:x="y">x</body></html>');

        $this->assertFalse($this->checker->check($mended)['well_formed'], 'the caller checks the result again and leaves the file');
    }

    private function assertWellFormed(string $text): void
    {
        $result = $this->checker->check($text);
        $this->assertTrue($result['well_formed'], json_encode($result['problems']) . "\n" . $text);
        $this->assertSame([], $result['problems']);
    }
}
