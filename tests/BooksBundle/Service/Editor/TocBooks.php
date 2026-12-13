<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;

/**
 * Books for the tests of the table of contents, written with EpubFixture:
 * - EPUB 3 with a nav (in the spine, with landmarks and a page list) and an NCX (with a page list); a first page with a
 *   byte order mark, Windows line breaks, &nbsp;, a heading in a comment, a ">" in an attribute, ruby, an id "toc-1"
 *   already used; a second page with an XHTML 1.1 DOCTYPE and a level jump (h1, then h3); a page that is not
 *   well-formed;
 * - EPUB 2 with an NCX only.
 */
final class TocBooks
{
    public const string OPF_PATH = 'OEBPS/content.opf';
    public const string NAV = 'OEBPS/Text/nav.xhtml';
    public const string NCX = 'OEBPS/toc.ncx';
    public const string CHAPTER_1 = 'OEBPS/Text/chapter1.xhtml';
    public const string CHAPTER_2 = 'OEBPS/Text/Chapter 2.xhtml';
    public const string BROKEN = 'OEBPS/Text/broken.xhtml';

    public static function epub3Opf(bool $withNcx = true, bool $withNav = true): string
    {
        $nav = $withNav ? '<item id="nav" href="Text/nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>' : '';
        $ncx = $withNcx ? '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>' : '';
        $navRef = $withNav ? '<itemref idref="nav"/>' : '';

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:identifier id="uid">urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>Toc Book</dc:title>
                <dc:language>en</dc:language>
                <meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>
              </metadata>
              <manifest>
                {$nav}
                {$ncx}
                <item id="ch1" href="Text/chapter1.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch2" href="Text/Chapter%202.xhtml" media-type="application/xhtml+xml"/>
                <item id="broken" href="Text/broken.xhtml" media-type="application/xhtml+xml"/>
              </manifest>
              <spine>
                {$navRef}
                <itemref idref="ch1"/>
                <itemref idref="ch2"/>
                <itemref idref="broken"/>
              </spine>
            </package>
            XML;
    }

    public static function chapter1(): string
    {
        $page = <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops">
            <head><title>One</title></head>
            <body>
            <!-- <h2>Not a heading</h2> -->
            <header><p id="toc-1">Before</p></header>
            <h1 class="chapter">Chapter&nbsp;One</h1>
            <p>Text &amp; more.</p><hr/>
            <h2 id="sec" title="a > b">A <ruby>Section<rt>sekushon</rt></ruby></h2>
            <h2 title='x'>Second<br/>Part</h2>
            <h3 class="sigil_not_in_toc"><img src="../Images/x.png" alt="Ornament"/></h3>
            </body>
            </html>

            XML;

        return "\u{FEFF}" . str_replace("\n", "\r\n", $page);
    }

    public static function chapter2(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">
            <html xmlns="http://www.w3.org/1999/xhtml">
            <head><title>Two</title></head>
            <body>
              <h1>Chapter Two: Caf&eacute;</h1>
              <h3>Deep</h3>
            </body>
            </html>
            XML;
    }

    public static function nav(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops">
              <head>
                <title>Contents</title>
              </head>
              <body>
                <nav epub:type="toc" id="toc">
                  <h1>Contents</h1>
                  <ol>
                    <li>
                      <a href="chapter1.xhtml">Chapter One</a>
                      <ol>
                        <li><a href="chapter1.xhtml#sec">A Section</a></li>
                      </ol>
                    </li>
                    <li><a href="Chapter%202.xhtml">Chapter Two</a></li>
                    <li><span>No link</span></li>
                  </ol>
                </nav>
                <nav epub:type="landmarks" hidden="">
                  <ol>
                    <li><a epub:type="bodymatter" href="chapter1.xhtml">Start</a></li>
                  </ol>
                </nav>
              </body>
            </html>

            XML;
    }

    public static function ncx(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
              <head>
                <meta name="dtb:uid" content="urn:uuid:12345678-1234-1234-1234-123456789abc"/>
                <meta name="dtb:depth" content="2"/>
              </head>
              <docTitle>
                <text>Toc Book</text>
              </docTitle>
              <navMap>
                <navPoint id="navPoint-1" playOrder="1">
                  <navLabel>
                    <text>Chapter One</text>
                  </navLabel>
                  <content src="Text/chapter1.xhtml"/>
                  <navPoint id="navPoint-2" playOrder="2">
                    <navLabel>
                      <text>A Section</text>
                    </navLabel>
                    <content src="Text/chapter1.xhtml#sec"/>
                  </navPoint>
                </navPoint>
              </navMap>
              <pageList>
                <pageTarget id="navPoint-3" type="normal" value="1" playOrder="3">
                  <navLabel><text>1</text></navLabel>
                  <content src="Text/chapter1.xhtml#p1"/>
                </pageTarget>
              </pageList>
            </ncx>

            XML;
    }

    public static function epub2Opf(): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:opf="http://www.idpf.org/2007/opf">
                <dc:identifier id="uid">x</dc:identifier>
                <dc:title>Old Toc Book</dc:title>
                <dc:language>en</dc:language>
              </metadata>
              <manifest>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
                <item id="ch1" href="Text/chapter1.xhtml" media-type="application/xhtml+xml"/>
                <item id="ch2" href="Text/Chapter%202.xhtml" media-type="application/xhtml+xml"/>
              </manifest>
              <spine toc="ncx">
                <itemref idref="ch1"/>
                <itemref idref="ch2"/>
              </spine>
            </package>
            XML;
    }

    /**
     * @param array<string, string|null> $replace entries replaced (null: left out)
     *
     * @return array{0: EpubWorkingCopy, 1: EpubPackage}
     */
    public static function openEpub3(EpubFixture $fixture, string $opf = '', array $replace = []): array
    {
        $entries = array_filter(array_replace([
            self::NAV => self::nav(),
            self::NCX => self::ncx(),
            self::CHAPTER_1 => self::chapter1(),
            self::CHAPTER_2 => self::chapter2(),
            self::BROKEN => "<html xmlns=\"http://www.w3.org/1999/xhtml\"><body><h1>Broken<p></body></html>\n",
        ], $replace), static fn (?string $content): bool => $content !== null);

        return self::open($fixture, $opf !== '' ? $opf : self::epub3Opf(), $entries);
    }

    /**
     * @return array{0: EpubWorkingCopy, 1: EpubPackage}
     */
    public static function openEpub2(EpubFixture $fixture): array
    {
        return self::open($fixture, self::epub2Opf(), [
            self::NCX => self::ncx(),
            self::CHAPTER_1 => self::chapter1(),
            self::CHAPTER_2 => self::chapter2(),
        ]);
    }

    /**
     * @param array<string, string> $entries
     *
     * @return array{0: EpubWorkingCopy, 1: EpubPackage}
     */
    private static function open(EpubFixture $fixture, string $opf, array $entries): array
    {
        $epub = $fixture->create($opf, $entries, 'library/book.epub', self::OPF_PATH);
        $copy = (new EpubWorkspace($fixture->path('share')))->extract($epub, 1);

        return [$copy, (new EpubPackageReader())->read($copy)];
    }
}
