<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\Tests\BooksBundle\Epub\EpubFixture;

/**
 * A small but complete EPUB 3 for the editor tests, written with EpubFixture: two chapters in the spine (the second
 * one first, so the spine order differs from the zip order), a chapter whose name has a space and a non-ASCII
 * letter (its href URL-encoded), a style sheet, a PNG cover, a font, a nav document and a file the manifest does
 * not list.
 */
final class EditorBook
{
    public const string OPF_PATH = 'OEBPS/content.opf';
    public const string CHAPTER_1 = 'OEBPS/Text/chapter1.xhtml';
    public const string CHAPTER_2 = 'OEBPS/Text/chapter2.xhtml';
    public const string CHAPTER_3 = 'OEBPS/Text/Chapter ü 3.xhtml';
    public const string STYLE = 'OEBPS/Styles/style.css';
    public const string COVER = 'OEBPS/Images/cover.png';
    public const string FONT = 'OEBPS/Fonts/serif.woff2';
    public const string NAV = 'OEBPS/nav.xhtml';
    public const string EXTRA = 'OEBPS/notes.txt';

    public static function opf(string $title = 'Original title'): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:identifier id="uid">urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>{$title}</dc:title>
                <dc:creator>Jane Writer</dc:creator>
                <dc:language>en</dc:language>
                <meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>
                <meta name="cover" content="cover"/>
              </metadata>
              <manifest>
                <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>
                <item id="ch1" href="Text/chapter1.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch3" href="Text/Chapter%20%C3%BC%203.xhtml" media-type="application/xhtml+xml"/>
                <item id="css" href="Styles/style.css" media-type="text/css"/>
                <item id="cover" href="Images/cover.png" media-type="image/png" properties="cover-image"/>
                <item id="font" href="Fonts/serif.woff2" media-type="font/woff2"/>
              </manifest>
              <spine>
                <itemref idref="ch2"/>
                <itemref idref="ch1"/>
                <itemref idref="ch3" linear="no"/>
              </spine>
            </package>
            XML;
    }

    public static function chapter(string $text): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <html xmlns="http://www.w3.org/1999/xhtml"><head><title>{$text}</title><link rel="stylesheet" href="../Styles/style.css"/></head>
            <body><p>{$text}</p><img src="../Images/cover.png" alt=""/></body></html>
            XML;
    }

    /**
     * Entries after mimetype, container.xml and the package document, in zip order.
     *
     * @return array<string, string>
     */
    public static function entries(): array
    {
        return [
            self::CHAPTER_1 => self::chapter('Chapter one'),
            self::CHAPTER_2 => self::chapter('Chapter two'),
            self::CHAPTER_3 => self::chapter('Chapter three'),
            self::STYLE => "p { margin: 0; }\n",
            self::COVER => EpubFixture::PNG,
            self::FONT => str_repeat("\x00\x01font", 64),
            self::NAV => self::chapter('Contents'),
            self::EXTRA => "not in the manifest\n",
        ];
    }

    /**
     * Writes the book in the fixture folder and returns its absolute path.
     */
    public static function create(EpubFixture $fixture, string $name = 'library/Series/Book.epub', string $title = 'Original title'): string
    {
        return $fixture->create(self::opf($title), self::entries(), $name, self::OPF_PATH);
    }
}
