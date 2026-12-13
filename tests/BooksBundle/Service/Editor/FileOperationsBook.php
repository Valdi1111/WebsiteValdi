<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\Tests\BooksBundle\Epub\EpubFixture;

/**
 * An EPUB 2 for the file operations tests (README §6.10), written with EpubFixture: what a rename or a delete must
 * handle in a real book.
 * - The package document has a guide, <meta name="cover">, an NCX as the spine's toc, a non-linear cover page, and
 *   hrefs URL-encoded ("Chapter%20%C3%BC.xhtml") or with XML escapes ("a&amp;b (1).png").
 * - Chapter 1 has a byte order mark, Windows line breaks with one Unix one, &nbsp; (XHTML 1.1 DOCTYPE), links with
 *   fragments in double and single quotes, an image with a srcset.
 * - Chapter ü (a space and a non-ASCII letter in its name) has a <style> element and a style attribute with url().
 * - The style sheet has url() quoted and not, @import, and a url() in a comment that must stay as it is.
 */
final class FileOperationsBook
{
    public const string OPF_PATH = 'OEBPS/content.opf';
    public const string NCX = 'OEBPS/toc.ncx';
    public const string COVER_PAGE = 'OEBPS/Text/cover.xhtml';
    public const string CHAPTER_1 = 'OEBPS/Text/chapter1.xhtml';
    public const string CHAPTER_U = 'OEBPS/Text/Chapter ü.xhtml';
    public const string STYLE = 'OEBPS/Styles/style.css';
    public const string FONTS_STYLE = 'OEBPS/Styles/fonts.css';
    public const string COVER = 'OEBPS/Images/cover.jpg';
    public const string PICTURE = 'OEBPS/Images/a&b (1).png';
    public const string FONT = 'OEBPS/Fonts/serif.ttf';

    public static function opf(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
                <dc:identifier id="uid">urn:uuid:87654321-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>Due</dc:title>
                <dc:language>it</dc:language>
                <meta name="cover" content="cover"/>
              </metadata>
              <manifest>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
                <item id="cover-page" href="Text/cover.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch1" href="Text/chapter1.xhtml" media-type="application/xhtml+xml"/>
                <item id="chu" href="Text/Chapter%20%C3%BC.xhtml" media-type="application/xhtml+xml"/>
                <item id="css" href="Styles/style.css" media-type="text/css"/>
                <item id="fonts" href="Styles/fonts.css" media-type="text/css"/>
                <item id="cover" href="Images/cover.jpg" media-type="image/jpeg"/>
                <item id="pic" href="Images/a&amp;b%20(1).png" media-type="image/png"/>
                <item id="font" href="Fonts/serif.ttf" media-type="application/x-font-ttf"/>
              </manifest>
              <spine toc="ncx">
                <itemref idref="cover-page" linear="no"/>
                <itemref idref="ch1"/>
                <itemref idref="chu" properties="page-spread-left"/>
              </spine>
              <guide>
                <reference type="cover" title="Cover" href="Text/cover.xhtml"/>
                <reference type="text" title="Start" href="Text/chapter1.xhtml#start"/>
              </guide>
            </package>
            XML;
    }

    /**
     * Chapter 1: byte order mark, "\r\n" line breaks but for the last line, &nbsp;.
     */
    public static function chapter1(): string
    {
        return "\u{FEFF}<?xml version=\"1.0\" encoding=\"UTF-8\"?>\r\n"
            . "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\" \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\r\n"
            . "<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>Uno</title>\r\n"
            . "<link href=\"../Styles/style.css\" rel=\"stylesheet\" type=\"text/css\" />\r\n"
            . "</head>\r\n"
            . "<body><p id=\"start\">Uno&nbsp;<a href=\"Chapter%20%C3%BC.xhtml#n1\">due</a> <a href='Chapter%20%C3%BC.xhtml'>ancora</a> <a href=\"#start\">qui</a> <a href=\"http://example.com/Text/chapter1.xhtml\">fuori</a></p>\r\n"
            . "<p><img src=\"../Images/a&amp;b%20(1).png\" srcset=\"../Images/a&amp;b%20(1).png 1x, ../Images/cover.jpg 2x\" alt=\"\" /></p></body></html>\n";
    }

    public static function chapterU(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">
            <html xmlns="http://www.w3.org/1999/xhtml"><head><title>Due</title>
            <style type="text/css">/*<![CDATA[*/ body { background: url(../Images/cover.jpg) } /*]]>*/</style>
            </head>
            <body><h1 id="n1">Due</h1><p style="background: url('../Images/a&amp;b%20(1).png')"><a href="chapter1.xhtml#start">Torna</a></p></body></html>

            XML;
    }

    public static function coverPage(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <html xmlns="http://www.w3.org/1999/xhtml"><head><title>Copertina</title></head>
            <body><div><img src="../Images/cover.jpg" alt="Copertina"/></div></body></html>

            XML;
    }

    public static function ncx(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
              <head><meta name="dtb:uid" content="urn:uuid:87654321-1234-1234-1234-123456789abc"/></head>
              <docTitle><text>Due</text></docTitle>
              <navMap>
                <navPoint id="np1" playOrder="1"><navLabel><text>Uno</text></navLabel><content src="Text/chapter1.xhtml#start"/></navPoint>
                <navPoint id="np2" playOrder="2"><navLabel><text>Due</text></navLabel><content src="Text/Chapter%20%C3%BC.xhtml"/></navPoint>
              </navMap>
            </ncx>

            XML;
    }

    public static function style(): string
    {
        return "@import 'fonts.css';\n"
            . "body { background: url('../Images/cover.jpg') }\n"
            . "p.pic { background: url(\"../Images/a&b%20(1).png\") }\n"
            . "/* url(../Images/cover.jpg) stays as it is in a comment */\n";
    }

    public static function fontsStyle(): string
    {
        return "@font-face { font-family: Serif; src: url(../Fonts/serif.ttf); }\n";
    }

    /**
     * @return array<string, string>
     */
    public static function entries(): array
    {
        return [
            self::NCX => self::ncx(),
            self::COVER_PAGE => self::coverPage(),
            self::CHAPTER_1 => self::chapter1(),
            self::CHAPTER_U => self::chapterU(),
            self::STYLE => self::style(),
            self::FONTS_STYLE => self::fontsStyle(),
            self::COVER => EpubFixture::JPEG,
            self::PICTURE => EpubFixture::PNG,
            self::FONT => str_repeat("\x00\x01font", 32),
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
