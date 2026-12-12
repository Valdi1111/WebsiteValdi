<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;

/**
 * Package documents for the tests of the metadata editor, and the working copy of a book built from one:
 * - EPUB 3 with refinements: a main title and a subtitle, creators with role and file-as refinements, Calibre's book
 *   producer, two identifiers (the unique one a UUID), a series as belongs-to-collection, unknown metas;
 * - EPUB 2 as Calibre writes it: xmlns:opf declared on <metadata>, opf:role / opf:file-as / opf:scheme attributes,
 *   dates with events, calibre:series, a language tag with an underscore, a byte order mark and Windows line breaks;
 *   its NCX (toc.ncx, the spine's toc) repeats the unique identifier as dtb:uid, and is in the book only when a test
 *   adds it.
 */
final class MetadataBooks
{
    public const string OPF_PATH = 'OEBPS/content.opf';
    public const string UUID = 'urn:uuid:12345678-1234-1234-1234-123456789abc';
    public const string NCX_PATH = 'OEBPS/toc.ncx';

    public static function epub3(string $metadata = ''): string
    {
        $metadata = $metadata !== '' ? $metadata : <<<XML
                <dc:identifier id="uid">urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:identifier id="isbn">urn:isbn:9780000000002</dc:identifier>
                <dc:title id="t1">The Book</dc:title>
                <dc:title id="t2">A Subtitle</dc:title>
                <meta refines="#t1" property="title-type">main</meta>
                <meta refines="#t2" property="title-type">subtitle</meta>
                <dc:creator id="c1">Jane Writer</dc:creator>
                <meta refines="#c1" property="role" scheme="marc:relators">aut</meta>
                <meta refines="#c1" property="file-as">Writer, Jane</meta>
                <meta refines="#c1" property="alternate-script" xml:lang="ja">ジェーン</meta>
                <dc:creator id="c2">Ann Artist</dc:creator>
                <meta refines="#c2" property="role" scheme="marc:relators">ill</meta>
                <dc:contributor id="p1">calibre (7.0) [https://calibre-ebook.com]</dc:contributor>
                <meta refines="#p1" property="role" scheme="marc:relators">bkp</meta>
                <dc:language>en</dc:language>
                <dc:publisher>Pub House</dc:publisher>
                <dc:date>2021-03-04</dc:date>
                <dc:subject>Fantasy</dc:subject>
                <dc:subject>Adventure</dc:subject>
                <dc:description>A long description &amp; more.</dc:description>
                <meta property="belongs-to-collection" id="s1">The Saga</meta>
                <meta refines="#s1" property="collection-type">series</meta>
                <meta refines="#s1" property="group-position">2</meta>
                <meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>
                <meta property="custom:unknown">keep me</meta>
                <meta name="cover" content="cover"/>
            XML;

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="uid">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
            {$metadata}
              </metadata>
              <manifest>
                <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>
                <item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml"/>
                <item id="font" href="Fonts/serif.otf" media-type="font/otf"/>
              </manifest>
              <spine>
                <itemref idref="ch1"/>
              </spine>
            </package>

            XML;
    }

    /**
     * Calibre's EPUB 2, with a byte order mark and Windows line breaks.
     */
    public static function epub2(string $metadataAttributes = ' xmlns:opf="http://www.idpf.org/2007/opf"', string $metadata = ''): string
    {
        $metadata = $metadata !== '' ? $metadata : <<<XML
                <dc:title>Old Book</dc:title>
                <dc:creator opf:role="aut" opf:file-as="Author, Old">Old Author</dc:creator>
                <dc:contributor opf:role="bkp">calibre (5.0) [https://calibre-ebook.com]</dc:contributor>
                <dc:date opf:event="modification">2020-05-05</dc:date>
                <dc:date opf:event="publication">2019-01-01T10:00:00+00:00</dc:date>
                <dc:identifier id="uuid_id" opf:scheme="uuid">0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0</dc:identifier>
                <dc:identifier opf:scheme="calibre">0f1e2d3c</dc:identifier>
                <dc:language>en_US</dc:language>
                <meta name="calibre:series" content="Old Saga"/>
                <meta name="calibre:series_index" content="1.0"/>
                <meta name="cover" content="cover"/>
                <meta name="calibre:timestamp" content="2020-05-05T10:00:00+00:00"/>
            XML;
        $opf = <<<XML
            <?xml version='1.0' encoding='utf-8'?>
            <package xmlns="http://www.idpf.org/2007/opf" unique-identifier="uuid_id" version="2.0">
              <metadata xmlns:dc="http://purl.org/dc/elements/1.1/"{$metadataAttributes}>
            {$metadata}
              </metadata>
              <manifest>
                <item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml"/>
                <item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>
              </manifest>
              <spine toc="ncx">
                <itemref idref="ch1"/>
              </spine>
            </package>

            XML;

        return "\u{FEFF}" . str_replace("\n", "\r\n", $opf);
    }

    /**
     * The NCX of the EPUB 2 book, with this dtb:uid.
     */
    public static function ncx(string $uid = '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0'): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">
              <head>
                <meta name="dtb:uid" content="{$uid}"/>
                <meta name="dtb:depth" content="1"/>
              </head>
              <docTitle><text>Old Book</text></docTitle>
              <navMap>
                <navPoint id="np1" playOrder="1"><navLabel><text>One</text></navLabel><content src="Text/ch1.xhtml"/></navPoint>
              </navMap>
            </ncx>

            XML;
    }

    public static function page(): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>One</title></head><body><h1>One</h1></body></html>\n";
    }

    /**
     * The working copy of a book with this package document (and a page, a nav, a font), with its package.
     *
     * @param array<string, string> $entries more entries
     *
     * @return array{0: EpubWorkingCopy, 1: EpubPackage}
     */
    public static function open(EpubFixture $fixture, string $opf, array $entries = [], string $opfPath = self::OPF_PATH): array
    {
        $epub = $fixture->create($opf, $entries + ['OEBPS/Text/ch1.xhtml' => self::page()], 'library/book.epub', $opfPath);
        $copy = (new EpubWorkspace($fixture->path('share')))->extract($epub, 1);

        return [$copy, (new EpubPackageReader())->read($copy)];
    }
}
