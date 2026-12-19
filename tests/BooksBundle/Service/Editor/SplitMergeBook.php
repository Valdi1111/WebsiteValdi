<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\Tests\BooksBundle\Epub\EpubFixture;

/**
 * An EPUB 3 for the split and merge tests (README §6.18), written with EpubFixture: what a split or a merge must keep
 * working in a real book.
 * - The package document has a nav (a table of contents and landmarks), an NCX as the spine's toc, a guide, and the
 *   svg property on chapter 1.
 * - Chapter 1 has a byte order mark and Windows line breaks, nested elements with ids, a character outside the BMP,
 *   links to places of itself ("#p3") and to itself by name, links to chapter 2, an SVG picture and a comment.
 * - Chapter 2 links to places of chapter 1, with and without a fragment.
 * - Chapter 3 is in another folder, links to chapter 2 and to an image from there, to itself by name and to places of
 *   itself (its <body> too), uses epub:type in its content, has another style sheet, a <style> block and attributes on
 *   its <body>; the nav (table of contents and landmarks), the NCX, the guide and chapter 1 link to it.
 */
final class SplitMergeBook
{
    public const string OPF_PATH = 'OEBPS/content.opf';
    public const string NAV = 'OEBPS/nav.xhtml';
    public const string NCX = 'OEBPS/toc.ncx';
    public const string CHAPTER_1 = 'OEBPS/Text/chapter1.xhtml';
    public const string CHAPTER_2 = 'OEBPS/Text/chapter2.xhtml';
    public const string CHAPTER_3 = 'OEBPS/Text/Part/chapter3.xhtml';
    public const string STYLE = 'OEBPS/Styles/style.css';
    public const string OTHER_STYLE = 'OEBPS/Styles/other.css';
    public const string IMAGE = 'OEBPS/Images/a.png';

    public static function opf(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:identifier id="uid">urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>Split and merge</dc:title>
                <dc:language>en</dc:language>
                <meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>
              </metadata>
              <manifest>
                <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
                <item id="ch1" href="Text/chapter1.xhtml" media-type="application/xhtml+xml" properties="svg"/>
                <item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch3" href="Text/Part/chapter3.xhtml" media-type="application/xhtml+xml" properties="scripted"/>
                <item id="css" href="Styles/style.css" media-type="text/css"/>
                <item id="other" href="Styles/other.css" media-type="text/css"/>
                <item id="img" href="Images/a.png" media-type="image/png"/>
              </manifest>
              <spine toc="ncx">
                <itemref idref="ch1" linear="no"/>
                <itemref idref="ch2"/>
                <itemref idref="ch3"/>
              </spine>
              <guide>
                <reference type="text" title="Start" href="Text/chapter1.xhtml#c1-start"/>
                <reference type="other.three" title="Three" href="Text/Part/chapter3.xhtml"/>
              </guide>
            </package>
            XML;
    }

    /**
     * Chapter 1: byte order mark, "\r\n" line breaks, an emoji (two UTF-16 units) in the <em> where the tests cut.
     */
    public static function chapter1(): string
    {
        return "\u{FEFF}" . str_replace("\n", "\r\n", <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="en">
            <head>
              <title>One</title>
              <link rel="stylesheet" type="text/css" href="../Styles/style.css"/>
            </head>
            <body id="body1" class="chapter">
            <div class="wrap" id="wrap">
            <h1 id="c1-start">One</h1>
            <p id="p1">First <a href="#p3">to three</a> and <a href="chapter1.xhtml#p1">self</a> &amp; <a href="Part/chapter3.xhtml#n3">far</a>.</p>
            <!-- a comment between paragraphs -->
            <p id="p2">Second <em id="em1">emphasis 😀 here</em> after.</p>
            <p id="p3">Third <a href="#p1">back</a> <a href="chapter2.xhtml#c2">next</a> <a href="Part/chapter3.xhtml#b3">part</a>.</p>
            <svg xmlns="http://www.w3.org/2000/svg" id="pic"><rect width="1" height="1"/></svg>
            </div>
            </body>
            </html>

            XML);
    }

    public static function chapter2(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="en">
            <head>
              <title>Two</title>
              <link rel="stylesheet" type="text/css" href="../Styles/style.css"/>
            </head>
            <body>
            <h1 id="c2">Two</h1>
            <p>Back to <a href="chapter1.xhtml#p3">three</a>, <a href="chapter1.xhtml#p1">one</a>, <a href="chapter1.xhtml">the start</a>, <a href="Part/chapter3.xhtml">on</a>.</p>
            </body>
            </html>

            XML;
    }

    public static function chapter3(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="en">
            <head>
              <title>Three</title>
              <link rel="stylesheet" type="text/css" href="../../Styles/other.css"/>
              <style type="text/css">p { color: red }</style>
            </head>
            <body id="b3" class="part" epub:type="bodymatter">
              <p>Three, see <a href="../chapter2.xhtml#c2">two</a> and <span id="n3" epub:type="keyword">this</span> <img src="../../Images/a.png" alt=""/>.</p>
              <p>More <a href="chapter3.xhtml#n3">here</a>, <a href="#n3">there</a>, <a href="#b3">top</a>.</p>
            </body>
            </html>

            XML;
    }

    public static function nav(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head>
            <body>
            <nav epub:type="toc"><ol>
              <li><a href="Text/chapter1.xhtml">One</a></li>
              <li><a href="Text/chapter1.xhtml#p3">One, three</a></li>
              <li><a href="Text/chapter2.xhtml">Two</a></li>
              <li><a href="Text/Part/chapter3.xhtml">Three</a></li>
            </ol></nav>
            <nav epub:type="landmarks"><ol>
              <li><a epub:type="bodymatter" href="Text/Part/chapter3.xhtml">Start</a></li>
              <li><a epub:type="loi" href="Text/chapter1.xhtml#pic">Pictures</a></li>
            </ol></nav>
            </body></html>

            XML;
    }

    public static function ncx(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
              <head><meta name="dtb:uid" content="urn:uuid:12345678-1234-1234-1234-123456789abc"/></head>
              <docTitle><text>Split and merge</text></docTitle>
              <navMap>
                <navPoint id="np1" playOrder="1"><navLabel><text>One</text></navLabel><content src="Text/chapter1.xhtml"/></navPoint>
                <navPoint id="np2" playOrder="2"><navLabel><text>Picture</text></navLabel><content src="Text/chapter1.xhtml#pic"/></navPoint>
                <navPoint id="np3" playOrder="3"><navLabel><text>Three</text></navLabel><content src="Text/Part/chapter3.xhtml#n3"/></navPoint>
              </navMap>
            </ncx>

            XML;
    }

    /**
     * @return array<string, string>
     */
    public static function entries(): array
    {
        return [
            self::NAV => self::nav(),
            self::NCX => self::ncx(),
            self::CHAPTER_1 => self::chapter1(),
            self::CHAPTER_2 => self::chapter2(),
            self::CHAPTER_3 => self::chapter3(),
            self::STYLE => "p { margin: 0; }\n",
            self::OTHER_STYLE => "p { margin: 1em; }\n",
            self::IMAGE => EpubFixture::PNG,
        ];
    }

    /**
     * Writes the book in the fixture folder and returns its absolute path.
     *
     * @param array<string, string> $replace entries written in place of the book's own (or added)
     */
    public static function create(EpubFixture $fixture, array $replace = [], ?string $opf = null): string
    {
        return $fixture->create($opf ?? self::opf(), array_replace(self::entries(), $replace), 'library/Series/Book.epub', self::OPF_PATH);
    }
}
