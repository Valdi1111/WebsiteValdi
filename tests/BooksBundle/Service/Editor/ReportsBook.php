<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\Tests\BooksBundle\Epub\EpubFixture;

/**
 * An EPUB 3 for the reports tests (README §6.16), written with EpubFixture, with something of everything the reports
 * look at:
 * - uses that are not links: the spine, the nav, an NCX known by its media type only, the cover image, a page named
 *   only by the guide, a fallback image, a media overlay (SMIL, which refers to its audio);
 * - links: a missing image, fragments that the page has (an id, an old <a name>) or not, links of a page to itself,
 *   a page out of the spine reached by a link, links that are not checked (#top, an EPUB CFI, a site);
 * - unused files: a page nothing links to and the image only it shows, a style sheet no page links to, an image, a
 *   font, a script, a file the manifest does not list;
 * - classes: used and unused ones in a style sheet (in @media, in :not(), in a selector list), in a <style> element,
 *   and classes no selector mentions;
 * - chapter 1 has a byte order mark and CRLF line breaks, and an emoji before its missing image on the same line.
 */
final class ReportsBook
{
    public const string OPF_PATH = 'OEBPS/content.opf';
    public const string NAV = 'OEBPS/nav.xhtml';
    public const string NCX = 'OEBPS/toc.ncx';
    public const string CHAPTER_1 = 'OEBPS/Text/ch1.xhtml';
    public const string CHAPTER_2 = 'OEBPS/Text/ch2.xhtml';
    public const string NOTES = 'OEBPS/Text/notes.xhtml';
    public const string GUIDE_ONLY = 'OEBPS/Text/colophon.xhtml';
    public const string ORPHAN = 'OEBPS/Text/orphan.xhtml';
    public const string STYLE = 'OEBPS/Styles/main.css';
    public const string FONTS_STYLE = 'OEBPS/Styles/fonts.css';
    public const string UNUSED_STYLE = 'OEBPS/Styles/unused.css';
    public const string COVER = 'OEBPS/Images/cover.png';
    public const string BACKGROUND = 'OEBPS/Images/bg.png';
    public const string PICTURE_SVG = 'OEBPS/Images/pic.svg';
    public const string PICTURE_PNG = 'OEBPS/Images/pic.png';
    public const string ORPHAN_IMAGE = 'OEBPS/Images/only-orphan.png';
    public const string UNUSED_IMAGE = 'OEBPS/Images/unused.png';
    public const string FONT = 'OEBPS/Fonts/f.woff2';
    public const string UNUSED_FONT = 'OEBPS/Fonts/unused.ttf';
    public const string SMIL = 'OEBPS/Audio/ch1.smil';
    public const string AUDIO = 'OEBPS/Audio/ch1.mp3';
    public const string SCRIPT = 'OEBPS/Misc/script.js';
    public const string STRAY = 'OEBPS/stray.txt';

    public static function opf(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:identifier id="uid">urn:uuid:11111111-2222-3333-4444-555555555555</dc:identifier>
                <dc:title>Reports</dc:title>
                <dc:language>en</dc:language>
                <meta property="dcterms:modified">2026-01-01T00:00:00Z</meta>
              </metadata>
              <manifest>
                <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
                <item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml" media-overlay="ch1-smil"/>
                <item id="ch2" href="Text/ch2.xhtml" media-type="application/xhtml+xml"/>
                <item id="notes" href="Text/notes.xhtml" media-type="application/xhtml+xml"/>
                <item id="colophon" href="Text/colophon.xhtml" media-type="application/xhtml+xml"/>
                <item id="orphan" href="Text/orphan.xhtml" media-type="application/xhtml+xml"/>
                <item id="css" href="Styles/main.css" media-type="text/css"/>
                <item id="fonts" href="Styles/fonts.css" media-type="text/css"/>
                <item id="unused-css" href="Styles/unused.css" media-type="text/css"/>
                <item id="cover" href="Images/cover.png" media-type="image/png" properties="cover-image"/>
                <item id="bg" href="Images/bg.png" media-type="image/png"/>
                <item id="pic" href="Images/pic.svg" media-type="image/svg+xml" fallback="pic-png"/>
                <item id="pic-png" href="Images/pic.png" media-type="image/png"/>
                <item id="only-orphan" href="Images/only-orphan.png" media-type="image/png"/>
                <item id="unused-png" href="Images/unused.png" media-type="image/png"/>
                <item id="font" href="Fonts/f.woff2" media-type="font/woff2"/>
                <item id="unused-font" href="Fonts/unused.ttf" media-type="font/ttf"/>
                <item id="ch1-smil" href="Audio/ch1.smil" media-type="application/smil+xml"/>
                <item id="ch1-audio" href="Audio/ch1.mp3" media-type="audio/mpeg"/>
                <item id="script" href="Misc/script.js" media-type="text/javascript"/>
              </manifest>
              <spine>
                <itemref idref="ch1"/>
                <itemref idref="ch2"/>
              </spine>
              <guide>
                <reference type="colophon" title="Colophon" href="Text/colophon.xhtml"/>
              </guide>
            </package>
            XML;
    }

    public static function nav(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head>
            <body><nav epub:type="toc"><ol>
            <li><a href="Text/ch1.xhtml">One</a></li>
            <li><a href="Text/ch2.xhtml#sec2">Two</a></li>
            <li><a href="Text/ch2.xhtml#nowhere">Gone</a></li>
            </ol></nav></body></html>

            XML;
    }

    public static function ncx(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
              <head><meta name="dtb:uid" content="urn:uuid:11111111-2222-3333-4444-555555555555"/></head>
              <docTitle><text>Reports</text></docTitle>
              <navMap><navPoint id="np1" playOrder="1"><navLabel><text>One</text></navLabel><content src="Text/ch1.xhtml#start"/></navPoint></navMap>
            </ncx>

            XML;
    }

    /**
     * Chapter 1: byte order mark and CRLF line breaks; line 6 has an emoji before the missing image (column 17 in
     * UTF-16 units: the emoji counts two).
     */
    public static function chapter1(): string
    {
        return "\u{FEFF}<?xml version=\"1.0\" encoding=\"UTF-8\"?>\r\n"
            . "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>One</title>\r\n"
            . "<link rel=\"stylesheet\" href=\"../Styles/main.css\"/>\r\n"
            . "</head>\r\n"
            . "<body><p id=\"start\" class=\"intro big\">One <a href=\"ch2.xhtml#sec2\">two</a> <a href=\"ch2.xhtml#nope\">nope</a> <a name=\"old\"></a></p>\r\n"
            . "<p>😀 <img src=\"../Images/missing.png\" alt=\"\"/> <a href=\"#start\">up</a> <a href=\"#gone\">gone</a> <a href=\"#old\">old</a></p>\r\n"
            . "<p class=\"used\"><a href=\"#top\">top</a> <a href=\"ch2.xhtml#epubcfi(/4/2)\">cfi</a> <a href=\"http://example.com/x.xhtml#y\">site</a></p>\r\n"
            . "<!-- <a href=\"#commented\">no</a> <p class=\"commented\"></p> -->\r\n"
            . "<script type=\"text/javascript\">//<![CDATA[\r\nvar a = '<a href=\"#scripted\" class=\"scripted\">';\r\n//]]></script>\r\n"
            . "</body></html>\r\n";
    }

    public static function chapter2(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <html xmlns="http://www.w3.org/1999/xhtml"><head><title>Two</title>
            <link rel="stylesheet" href="../Styles/main.css"/>
            <style type="text/css">/*<![CDATA[*/
            .inline-unused { color: red }
            p.used > .inline-used { color: blue }
            /*]]>*/</style>
            </head>
            <body><h2 id="sec2" class="no-rule">Two</h2>
            <p class="inline-used used no-rule"><a href="notes.xhtml#n1">note</a> <img src="../Images/pic.svg" alt=""/></p></body></html>

            XML;
    }

    public static function notes(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <html xmlns="http://www.w3.org/1999/xhtml"><head><title>Notes</title></head>
            <body><p id="n1">A note.</p></body></html>

            XML;
    }

    public static function page(string $title, string $body = ''): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <html xmlns="http://www.w3.org/1999/xhtml"><head><title>{$title}</title></head>
            <body>{$body}</body></html>

            XML;
    }

    public static function style(): string
    {
        return "@import \"fonts.css\";\n"
            . "body { background: url(../Images/bg.png) }\n"
            . ".intro { font-weight: bold }\n"
            . ".unused-rule { color: red }\n"
            . "@media print {\n"
            . "  .print-only { display: none }\n"
            . "}\n"
            . "p:not(.never) { margin: 0 }\n"
            . ".big, .never2 { font-size: 2em }\n";
    }

    public static function smil(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <smil xmlns="http://www.w3.org/ns/SMIL" version="3.0"><body>
            <par><text src="../Text/ch1.xhtml#start"/><audio src="ch1.mp3" clipBegin="0s" clipEnd="1s"/></par>
            </body></smil>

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
            self::NOTES => self::notes(),
            self::GUIDE_ONLY => self::page('Colophon'),
            self::ORPHAN => self::page('Orphan', '<p><img src="../Images/only-orphan.png" alt=""/></p>'),
            self::STYLE => self::style(),
            self::FONTS_STYLE => "@font-face { font-family: F; src: url(../Fonts/f.woff2) format('woff2'); }\n",
            self::UNUSED_STYLE => ".lonely { color: green }\n",
            self::COVER => EpubFixture::PNG,
            self::BACKGROUND => EpubFixture::PNG,
            self::PICTURE_SVG => "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 10 10\"><rect class=\"svg-class\" width=\"10\" height=\"10\"/></svg>\n",
            self::PICTURE_PNG => EpubFixture::PNG,
            self::ORPHAN_IMAGE => EpubFixture::PNG,
            self::UNUSED_IMAGE => EpubFixture::PNG,
            self::FONT => str_repeat("\x00\x01font", 16),
            self::UNUSED_FONT => str_repeat("\x00\x02font", 16),
            self::SMIL => self::smil(),
            self::AUDIO => str_repeat("\xFF\xFB", 32),
            self::SCRIPT => "document.body.classList.add('scripted');\n",
            self::STRAY => "Not in the manifest.\n",
        ];
    }

    /**
     * Writes the book in the fixture folder and returns its absolute path.
     */
    public static function create(EpubFixture $fixture, string $name = 'library/Series/Book.epub'): string
    {
        return $fixture->create(self::opf(), self::entries(), $name, self::OPF_PATH);
    }
}
