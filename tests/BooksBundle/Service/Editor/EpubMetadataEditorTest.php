<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Api\EditorMetadataInput;
use App\BooksBundle\Model\Epub\EpubCreator;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\Epub\EpubXmlNodes;
use App\BooksBundle\Service\Editor\EpubMetadataEditor;
use App\BooksBundle\Service\Editor\EpubPacker;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The metadata editor on real working copies (EPUB 3 with refinements, Calibre's EPUB 2 with a byte order mark and
 * Windows line breaks):
 * - read() gives the values as the library reads them, whole, with the index of each element;
 * - sending them back unchanged writes nothing; a change touches only its element, in the form the element has
 *   (refinements, opf: attributes), keeps the unknown metas and the other refinements, and sets dcterms:modified in
 *   EPUB 3 only;
 * - new elements land after the entry before them, removed ones take their refinements with them, a new order moves
 *   the elements (or renumbers display-seq);
 * - no "opf:meta" nor "xmlns:default" in a file that declares xmlns:opf, or does not;
 * - values are trimmed as the editor page trims them, so an untouched form writes nothing;
 * - the unique identifier cannot be removed, the keys of obfuscated fonts cannot change, a new value of it goes into
 *   the NCX's dtb:uid too, an old etag is a conflict, formats (dates that exist) are checked only on the values that
 *   change;
 * - a new series does not take the volume of a calibre:series_index left without its series;
 * - what is written is what EpubMetadataExtractor reads at the next Save.
 */
class EpubMetadataEditorTest extends TestCase
{
    private const string NOW = '2026-12-12T10:20:30Z';

    private EpubFixture $fixture;
    private EpubMetadataEditor $editor;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->editor = new EpubMetadataEditor(new MockClock(new \DateTimeImmutable('2026-12-12 11:20:30', new \DateTimeZone('Europe/Rome'))));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testAnEpub3BookIsReadAsTheLibraryReadsItButWhole(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());

        $model = $this->editor->read($copy, $package);

        $this->assertSame(sha1_file($copy->pathOf(MetadataBooks::OPF_PATH)), $model['etag']);
        $this->assertSame(MetadataBooks::OPF_PATH, $model['opf_path']);
        $this->assertTrue($model['epub3']);
        $this->assertSame('The Book', $model['title']);
        $this->assertSame([
            ['index' => 0, 'name' => 'Jane Writer', 'role' => 'aut', 'file_as' => 'Writer, Jane'],
            ['index' => 1, 'name' => 'Ann Artist', 'role' => 'ill', 'file_as' => null],
        ], $model['creators']);
        // Calibre's book producer, which the library leaves out, is a contributor here
        $this->assertSame([['index' => 0, 'name' => 'calibre (7.0) [https://calibre-ebook.com]', 'role' => 'bkp', 'file_as' => null]], $model['contributors']);
        $this->assertSame([['index' => 0, 'value' => 'en']], $model['languages']);
        $this->assertSame('Pub House', $model['publisher']);
        $this->assertSame('2021-03-04', $model['date']);
        $this->assertSame('A long description & more.', $model['description']);
        $this->assertSame([['index' => 0, 'value' => 'Fantasy'], ['index' => 1, 'value' => 'Adventure']], $model['subjects']);
        $this->assertSame([
            ['index' => 0, 'value' => MetadataBooks::UUID, 'scheme' => null, 'id' => 'uid', 'unique' => true, 'locked' => false],
            ['index' => 1, 'value' => 'urn:isbn:9780000000002', 'scheme' => null, 'id' => 'isbn', 'unique' => false, 'locked' => false],
        ], $model['identifiers']);
        $this->assertNull($model['rights']);
        $this->assertSame('The Saga', $model['series']);
        $this->assertSame('2', $model['series_index']);
        $this->assertSame('2024-01-01T00:00:00Z', $model['modified']);
        $this->assertSame(['idpf' => false, 'adobe' => false], $model['font_obfuscation']);
    }

    public function testACalibreEpub2BookIsRead(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2());

        $model = $this->editor->read($copy, $package);

        $this->assertFalse($model['epub3']);
        $this->assertSame('Old Book', $model['title']);
        $this->assertSame([['index' => 0, 'name' => 'Old Author', 'role' => 'aut', 'file_as' => 'Author, Old']], $model['creators']);
        // The publication date, not the first one
        $this->assertSame('2019-01-01T10:00:00+00:00', $model['date']);
        $this->assertSame([['index' => 0, 'value' => 'en_US']], $model['languages']);
        $this->assertSame('uuid', $model['identifiers'][0]['scheme']);
        $this->assertTrue($model['identifiers'][0]['unique']);
        $this->assertSame('Old Saga', $model['series']);
        $this->assertSame('1.0', $model['series_index']);
        $this->assertNull($model['modified']);
    }

    public function testSendingTheMetadataBackUnchangedWritesNothing(): void
    {
        foreach ([MetadataBooks::epub3(), MetadataBooks::epub2(), MetadataBooks::epub2('')] as $opf) {
            [$copy, $package] = MetadataBooks::open($this->fixture, $opf);
            $before = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));

            $model = $this->editor->write($copy, $package, self::input($this->editor->read($copy, $package)));

            $this->assertSame([], $copy->getWrittenNames());
            $this->assertSame($before, file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)));
            $this->assertSame(sha1($before), $model['etag']);
        }
    }

    public function testTheEditorTrimsAsTheEditorPageDoes(): void
    {
        // String.prototype.trim(): ASCII white space, U+FEFF, the line and paragraph separators, every space separator
        $this->assertSame('x y', EpubXmlNodes::trim("\u{3000}\u{00A0}\u{FEFF}\u{2028}\u{2029}\f\v\t\r\n x y \u{202F}\u{3000}"));
        // but not U+0085, U+180E nor U+200B, which JavaScript keeps
        $this->assertSame("\u{0085}x\u{180E}\u{200B}", EpubXmlNodes::trim("\u{0085}x\u{180E}\u{200B}"));
    }

    public function testValuesTheEditorPageSendsBackTrimmedAreNoChange(): void
    {
        $opf = str_replace(
            ['<dc:title id="t1">The Book</dc:title>', '<dc:creator id="c2">Ann Artist</dc:creator>', '<dc:subject>Fantasy</dc:subject>', '<dc:publisher>Pub House</dc:publisher>'],
            ["<dc:title id=\"t1\">The Book\u{3000}</dc:title>", "<dc:creator id=\"c2\">Ann Artist\u{00A0}</dc:creator>", "<dc:subject>\u{2028}Fantasy</dc:subject>", "<dc:publisher>\u{FEFF}Pub House</dc:publisher>"],
            MetadataBooks::epub3(),
        );
        [$copy, $package] = MetadataBooks::open($this->fixture, $opf);
        $model = $this->editor->read($copy, $package);
        $this->assertSame('The Book', $model['title']);

        // What MetadataDrawer.jsx sends for a form nobody touched: the values as JavaScript trims them
        $creators = $model['creators'];
        $creators[1]['name'] = 'Ann Artist';
        $this->editor->write($copy, $package, self::input($model, [
            'title' => 'The Book',
            'creators' => $creators,
            'subjects' => [['index' => 0, 'value' => 'Fantasy'], ['index' => 1, 'value' => 'Adventure']],
            'publisher' => 'Pub House',
        ]));

        $this->assertSame([], $copy->getWrittenNames());
    }

    public function testAChangeInEpub3TouchesItsElementOnlyAndSetsModified(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $model = $this->editor->read($copy, $package);
        $creators = $model['creators'];
        $creators[0]['role'] = 'edt';
        $creators[0]['file_as'] = 'Writer, J.';
        $creators[] = ['index' => null, 'name' => 'Tom Translator', 'role' => 'trl', 'file_as' => 'Translator, Tom'];

        $result = $this->editor->write($copy, $package, self::input($model, ['title' => 'The New Book', 'creators' => $creators]));

        $this->assertSame([MetadataBooks::OPF_PATH], $copy->getWrittenNames());
        $expected = str_replace(
            [
                '<dc:title id="t1">The Book</dc:title>',
                '<meta refines="#c1" property="role" scheme="marc:relators">aut</meta>',
                '<meta refines="#c1" property="file-as">Writer, Jane</meta>',
                "<meta refines=\"#c2\" property=\"role\" scheme=\"marc:relators\">ill</meta>\n",
                '<meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>',
            ],
            [
                '<dc:title id="t1">The New Book</dc:title>',
                '<meta refines="#c1" property="role" scheme="marc:relators">edt</meta>',
                '<meta refines="#c1" property="file-as">Writer, J.</meta>',
                "<meta refines=\"#c2\" property=\"role\" scheme=\"marc:relators\">ill</meta>\n"
                . "    <dc:creator id=\"creator1\">Tom Translator</dc:creator>\n"
                . "    <meta refines=\"#creator1\" property=\"role\" scheme=\"marc:relators\">trl</meta>\n"
                . "    <meta refines=\"#creator1\" property=\"file-as\">Translator, Tom</meta>\n",
                '<meta property="dcterms:modified">' . self::NOW . '</meta>',
            ],
            MetadataBooks::epub3(),
        );
        $this->assertSame($expected, file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)));
        $this->assertSame(self::NOW, $result['modified']);
        $this->assertSame(sha1($expected), $result['etag']);
        $this->assertSame(['index' => 2, 'name' => 'Tom Translator', 'role' => 'trl', 'file_as' => 'Translator, Tom'], $result['creators'][2]);
    }

    public function testCalibreEpub2GetsOpfAttributesWithoutOpfMetaKeepingItsBomAndLineBreaks(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2());
        $model = $this->editor->read($copy, $package);
        $creators = $model['creators'];
        $creators[] = ['index' => null, 'name' => 'Ill Ustrator', 'role' => 'ill', 'file_as' => 'Ustrator, Ill'];

        $this->editor->write($copy, $package, self::input($model, [
            'creators' => $creators,
            'seriesIndex' => '2',
            'rights' => 'All rights reserved',
        ]));

        $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        $this->assertSame(str_replace(
            [
                "<dc:creator opf:role=\"aut\" opf:file-as=\"Author, Old\">Old Author</dc:creator>\r\n",
                '<meta name="calibre:series_index" content="1.0"/>',
                "<dc:language>en_US</dc:language>\r\n",
            ],
            [
                "<dc:creator opf:role=\"aut\" opf:file-as=\"Author, Old\">Old Author</dc:creator>\r\n"
                . "    <dc:creator opf:role=\"ill\" opf:file-as=\"Ustrator, Ill\">Ill Ustrator</dc:creator>\r\n",
                '<meta name="calibre:series_index" content="2"/>',
                "<dc:language>en_US</dc:language>\r\n    <dc:rights>All rights reserved</dc:rights>\r\n",
            ],
            MetadataBooks::epub2(),
        ), $written);
        $this->assertStringNotContainsString('opf:meta', $written);
        $this->assertStringNotContainsString('xmlns:default', $written);
        $this->assertStringNotContainsString('dcterms:modified', $written);
    }

    public function testAnEpub2WithoutTheOpfPrefixGetsItDeclared(): void
    {
        $metadata = '    <dc:title>T</dc:title>' . "\n" . '    <dc:creator>A</dc:creator>' . "\n" . '    <dc:identifier id="uuid_id">x</dc:identifier>' . "\n" . '    <dc:language>en</dc:language>';
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2('', $metadata));
        $model = $this->editor->read($copy, $package);
        $creators = $model['creators'];
        $creators[0]['role'] = 'aut';
        $creators[0]['file_as'] = 'A, Mr';

        $this->editor->write($copy, $package, self::input($model, ['creators' => $creators, 'series' => 'New Saga', 'seriesIndex' => '3']));

        $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        // On the root: declared on <metadata>, which is in that namespace, libxml would rename it <opf:metadata>
        $this->assertStringContainsString('<package xmlns="http://www.idpf.org/2007/opf" xmlns:opf="http://www.idpf.org/2007/opf" unique-identifier="uuid_id" version="2.0">', $written);
        $this->assertStringContainsString("\r\n  <metadata xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\r\n", $written);
        // The second attribute takes the prefix the first one declared
        $this->assertStringContainsString('<dc:creator opf:role="aut" opf:file-as="A, Mr">A</dc:creator>', $written);
        $this->assertSame(1, substr_count($written, 'xmlns:opf'));
        // A new series of an EPUB 2 book is Calibre's
        $this->assertStringContainsString("<dc:language>en</dc:language>\r\n    <meta name=\"calibre:series\" content=\"New Saga\"/>\r\n    <meta name=\"calibre:series_index\" content=\"3\"/>\r\n  </metadata>", $written);
        $this->assertStringNotContainsString('xmlns:default', $written);
        $this->assertStringNotContainsString('opf:meta', $written);
    }

    public function testAnEpub2DeclaringTheOpfPrefixOnItsRootUsesIt(): void
    {
        $metadata = '    <dc:title>T</dc:title>' . "\n" . '    <dc:creator>A</dc:creator>' . "\n" . '    <dc:identifier id="uuid_id" opf:scheme="uuid">x</dc:identifier>' . "\n" . '    <dc:language>en</dc:language>';
        $opf = str_replace('<package xmlns="http://www.idpf.org/2007/opf"', '<package xmlns="http://www.idpf.org/2007/opf" xmlns:opf="http://www.idpf.org/2007/opf"', MetadataBooks::epub2('', $metadata));
        [$copy, $package] = MetadataBooks::open($this->fixture, $opf);
        $model = $this->editor->read($copy, $package);
        $creators = $model['creators'];
        $creators[0]['role'] = 'aut';
        $creators[0]['file_as'] = 'A, Mr';
        $identifiers = array_map(self::identifier(...), $model['identifiers']);
        $identifiers[0]['scheme'] = 'UUID';

        $this->editor->write($copy, $package, self::input($model, ['creators' => $creators, 'identifiers' => $identifiers]));

        $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        $this->assertSame(str_replace(
            ['<dc:creator>A</dc:creator>', 'opf:scheme="uuid"'],
            ['<dc:creator opf:role="aut" opf:file-as="A, Mr">A</dc:creator>', 'opf:scheme="UUID"'],
            $opf,
        ), $written);
    }

    public function testAPackageWithPrefixedElementsGetsPrefixedMetas(): void
    {
        $opf = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <opf:package xmlns:opf="http://www.idpf.org/2007/opf" version="2.0" unique-identifier="id">
              <opf:metadata xmlns:dc="http://purl.org/dc/elements/1.1/">
                <dc:title>T</dc:title>
                <dc:identifier id="id">x</dc:identifier>
                <dc:language>en</dc:language>
              </opf:metadata>
              <opf:manifest/>
              <opf:spine/>
            </opf:package>
            XML;
        [$copy, $package] = MetadataBooks::open($this->fixture, $opf);
        $model = $this->editor->read($copy, $package);

        $this->editor->write($copy, $package, self::input($model, ['series' => 'S', 'creators' => [['index' => null, 'name' => 'A', 'role' => 'aut', 'file_as' => null]]]));

        $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        // The first creator after the last Dublin Core element, the series at the end
        $this->assertStringContainsString("<dc:language>en</dc:language>\n    <dc:creator opf:role=\"aut\">A</dc:creator>\n    <opf:meta name=\"calibre:series\" content=\"S\"/>\n  </opf:metadata>", $written);
    }

    public function testRemovedElementsTakeTheirRefinementsAndIndentationWithThem(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $model = $this->editor->read($copy, $package);

        $this->editor->write($copy, $package, self::input($model, [
            'creators' => [$model['creators'][1]],
            'subjects' => [$model['subjects'][1]],
            'publisher' => '',
            'series' => null,
        ]));

        $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        foreach (['Jane Writer', '#c1', 'Fantasy', 'Pub House', 'The Saga', '#s1'] as $gone) {
            $this->assertStringNotContainsString($gone, $written);
        }
        $this->assertStringContainsString("<dc:language>en</dc:language>\n    <dc:date>2021-03-04</dc:date>\n    <dc:subject>Adventure</dc:subject>", $written);
        $this->assertStringContainsString('<meta property="custom:unknown">keep me</meta>', $written);
        $this->assertStringNotContainsString("\n\n", $written);
    }

    public function testANewOrderMovesTheElementsWithTheirRefinements(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $model = $this->editor->read($copy, $package);

        $result = $this->editor->write($copy, $package, self::input($model, ['creators' => array_reverse($model['creators'])]));

        $this->assertStringContainsString(
            "<meta refines=\"#t2\" property=\"title-type\">subtitle</meta>\n"
            . "    <dc:creator id=\"c2\">Ann Artist</dc:creator>\n"
            . "    <meta refines=\"#c2\" property=\"role\" scheme=\"marc:relators\">ill</meta>\n"
            . "    <dc:creator id=\"c1\">Jane Writer</dc:creator>\n"
            . "    <meta refines=\"#c1\" property=\"role\" scheme=\"marc:relators\">aut</meta>\n"
            . "    <meta refines=\"#c1\" property=\"file-as\">Writer, Jane</meta>\n"
            . "    <meta refines=\"#c1\" property=\"alternate-script\" xml:lang=\"ja\">ジェーン</meta>\n"
            . "    <dc:contributor id=\"p1\">",
            file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)),
        );
        $this->assertSame(['Ann Artist', 'Jane Writer'], array_column($result['creators'], 'name'));
    }

    public function testABookOrderedByDisplaySeqGetsItsNumbersChangedInstead(): void
    {
        $metadata = <<<XML
                <dc:identifier id="uid">x</dc:identifier>
                <dc:title>T</dc:title>
                <dc:creator id="a">First</dc:creator>
                <dc:creator id="b">Second</dc:creator>
                <meta refines="#a" property="display-seq">2</meta>
                <meta refines="#b" property="display-seq">1</meta>
                <dc:language>en</dc:language>
                <meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>
            XML;
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3($metadata));
        $model = $this->editor->read($copy, $package);
        $this->assertSame(['Second', 'First'], array_column($model['creators'], 'name'));

        // Unchanged: nothing written, although the numbers are not 1 and 2 in document order
        $this->editor->write($copy, $package, self::input($model));
        $this->assertSame([], $copy->getWrittenNames());

        $result = $this->editor->write($copy, $package, self::input($model, ['creators' => array_reverse($model['creators'])]));

        $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        $this->assertStringContainsString("<dc:creator id=\"a\">First</dc:creator>\n    <dc:creator id=\"b\">Second</dc:creator>\n    <meta refines=\"#a\" property=\"display-seq\">1</meta>\n    <meta refines=\"#b\" property=\"display-seq\">2</meta>", $written);
        $this->assertSame(['First', 'Second'], array_column($result['creators'], 'name'));
    }

    public function testTheUniqueIdentifierCannotBeRemoved(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $model = $this->editor->read($copy, $package);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('unique identifier');
        try {
            $this->editor->write($copy, $package, self::input($model, ['identifiers' => [self::identifier($model['identifiers'][1])]]));
        } finally {
            $this->assertSame([], $copy->getWrittenNames());
        }
    }

    public function testTheUniqueIdentifierCanChangeWhenNoFontDependsOnIt(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $model = $this->editor->read($copy, $package);
        $identifiers = array_map(self::identifier(...), $model['identifiers']);
        $identifiers[0]['value'] = 'urn:uuid:00000000-0000-0000-0000-000000000000';
        $identifiers[] = ['index' => null, 'value' => 'urn:asin:B000000', 'scheme' => 'ignored in EPUB 3'];

        $result = $this->editor->write($copy, $package, self::input($model, ['identifiers' => $identifiers]));

        $this->assertSame('urn:uuid:00000000-0000-0000-0000-000000000000', $result['identifiers'][0]['value']);
        $this->assertTrue($result['identifiers'][0]['unique']);
        $this->assertStringContainsString("<dc:identifier id=\"isbn\">urn:isbn:9780000000002</dc:identifier>\n    <dc:identifier>urn:asin:B000000</dc:identifier>\n", file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)));
    }

    public function testANewUniqueIdentifierGoesIntoTheDtbUidOfTheNcx(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2(), [MetadataBooks::NCX_PATH => MetadataBooks::ncx()]);
        $model = $this->editor->read($copy, $package);

        // Another change leaves the NCX alone
        $this->editor->write($copy, $package, self::input($model, ['title' => 'Renamed']));
        $this->assertSame([MetadataBooks::OPF_PATH], $copy->getWrittenNames());

        $model = $this->editor->read($copy, $package);
        $identifiers = array_map(self::identifier(...), $model['identifiers']);
        $identifiers[0]['value'] = 'urn:uuid:00000000-0000-0000-0000-000000000000';
        $this->editor->write($copy, $package, self::input($model, ['identifiers' => $identifiers]));

        $this->assertSame([MetadataBooks::OPF_PATH, MetadataBooks::NCX_PATH], $copy->getWrittenNames());
        // The dtb:uid only: the rest of the NCX as it was
        $this->assertSame(MetadataBooks::ncx('urn:uuid:00000000-0000-0000-0000-000000000000'), file_get_contents($copy->pathOf(MetadataBooks::NCX_PATH)));
    }

    public function testAnNcxThatCannotBeLoadedStopsAChangeOfTheUniqueIdentifierOnly(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2(), [MetadataBooks::NCX_PATH => "<ncx><head></ncx>\n"]);
        $model = $this->editor->read($copy, $package);
        $identifiers = array_map(self::identifier(...), $model['identifiers']);
        $identifiers[0]['value'] = 'urn:uuid:00000000-0000-0000-0000-000000000000';

        try {
            $this->editor->write($copy, $package, self::input($model, ['identifiers' => $identifiers]));
            $this->fail('The unique identifier changed, and the NCX kept the old one.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('The NCX repeats the unique identifier', $e->getMessage());
        }
        $this->assertSame([], $copy->getWrittenNames());

        // The other changes do not need the NCX
        $this->editor->write($copy, $package, self::input($model, ['title' => 'Renamed']));
        $this->assertSame([MetadataBooks::OPF_PATH], $copy->getWrittenNames());
    }

    public function testTheKeyOfIdpfObfuscatedFontsCannotChange(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3(), self::obfuscatedFont(EpubEncryption::IDPF_FONT_OBFUSCATION));
        $model = $this->editor->read($copy, $package);
        $this->assertSame(['idpf' => true, 'adobe' => false], $model['font_obfuscation']);
        $this->assertTrue($model['identifiers'][0]['locked']);
        $this->assertFalse($model['identifiers'][1]['locked']);
        $identifiers = array_map(self::identifier(...), $model['identifiers']);

        // Another identifier may change
        $changed = $identifiers;
        $changed[1]['value'] = 'urn:isbn:9781111111113';
        $this->editor->write($copy, $package, self::input($model, ['identifiers' => $changed]));
        $this->assertSame([MetadataBooks::OPF_PATH], $copy->getWrittenNames());

        $model = $this->editor->read($copy, $package);
        $identifiers = array_map(self::identifier(...), $model['identifiers']);
        $identifiers[0]['value'] = 'urn:uuid:00000000-0000-0000-0000-000000000000';
        $before = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
        try {
            $this->editor->write($copy, $package, self::input($model, ['identifiers' => $identifiers]));
            $this->fail('The key of the fonts changed.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('obfuscated fonts', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)));
    }

    public function testTheKeyOfAdobeObfuscatedFontsCannotChangeByReorderingTheIdentifiers(): void
    {
        $metadata = <<<XML
                <dc:identifier id="uid">urn:isbn:9780000000002</dc:identifier>
                <dc:identifier>urn:uuid:12345678-1234-1234-1234-123456789abc</dc:identifier>
                <dc:identifier>urn:uuid:aaaaaaaa-1234-1234-1234-123456789abc</dc:identifier>
                <dc:title>T</dc:title>
                <dc:language>en</dc:language>
            XML;
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3($metadata), self::obfuscatedFont(EpubEncryption::ADOBE_FONT_OBFUSCATION));
        $model = $this->editor->read($copy, $package);
        $this->assertSame([false, true, false], array_column($model['identifiers'], 'locked'));
        $identifiers = array_map(self::identifier(...), $model['identifiers']);

        $this->expectException(EditorException::class);
        $this->editor->write($copy, $package, self::input($model, ['identifiers' => [$identifiers[0], $identifiers[2], $identifiers[1]]]));
    }

    public function testAnOldEtagIsAConflict(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $model = $this->editor->read($copy, $package);
        $model['etag'] = sha1('another version');

        $this->expectException(EditorConflictException::class);
        $this->editor->write($copy, $package, self::input($model, ['title' => 'Changed']));
    }

    public function testFormatsAreCheckedOnTheValuesThatChangeOnly(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2());
        $model = $this->editor->read($copy, $package);

        // "en_US" is not a language tag, but it is the book's own: unchanged, it does not stop the other changes
        $this->editor->write($copy, $package, self::input($model, ['publisher' => 'New Publisher']));
        $this->assertSame([MetadataBooks::OPF_PATH], $copy->getWrittenNames());

        $model = $this->editor->read($copy, $package);
        foreach ([
            ['date' => '12/03/2020'],
            ['languages' => [['index' => 0, 'value' => 'en US']]],
            ['creators' => [['index' => 0, 'name' => 'Old Author', 'role' => 'not a role', 'file_as' => null]]],
            ['seriesIndex' => 'two'],
        ] as $change) {
            try {
                $this->editor->write($copy, $package, self::input($model, $change));
                $this->fail(sprintf('%s was accepted.', json_encode($change)));
            } catch (EditorException $e) {
                $this->assertNotInstanceOf(EditorConflictException::class, $e);
            }
        }
    }

    public function testADateMustBeADayThatExists(): void
    {
        [$copy, $package] = MetadataBooks::open($this->fixture, str_replace('<dc:date>2021-03-04</dc:date>', '<dc:date>2021-02-30</dc:date>', MetadataBooks::epub3()));
        $model = $this->editor->read($copy, $package);

        // The book's own impossible date, unchanged, does not stop the other changes
        $this->editor->write($copy, $package, self::input($model, ['publisher' => 'New Publisher']));
        $this->assertStringContainsString('<dc:date>2021-02-30</dc:date>', file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)));

        $model = $this->editor->read($copy, $package);
        foreach (['2021-13-45', '2021-02-30T25:61', '2021-02-29', '2021-13', '0000', '2021-03-04T10:00:60', '2021-03-04T24:00', '2021-03-04T10:00+14:30'] as $date) {
            try {
                $this->editor->write($copy, $package, self::input($model, ['date' => $date]));
                $this->fail(sprintf('"%s" was accepted.', $date));
            } catch (EditorException $e) {
                $this->assertStringContainsString('is not a date', $e->getMessage());
            }
        }

        $result = $this->editor->write($copy, $package, self::input($model, ['date' => '2020-02-29T23:59:59.5-14:00']));
        $this->assertSame('2020-02-29T23:59:59.5-14:00', $result['date']);
    }

    public function testAnIndexLeftWithoutItsSeriesDoesNotGiveANewSeriesItsVolume(): void
    {
        $orphan = '    <meta name="calibre:series_index" content="7.0"/>';
        foreach ([
            'EPUB 2' => MetadataBooks::epub2('', "    <dc:title>T</dc:title>\n    <dc:identifier id=\"uuid_id\">x</dc:identifier>\n    <dc:language>en</dc:language>\n" . $orphan),
            'EPUB 3' => MetadataBooks::epub3("    <dc:identifier id=\"uid\">x</dc:identifier>\n    <dc:title>T</dc:title>\n    <dc:language>en</dc:language>\n" . $orphan . "\n    <meta property=\"dcterms:modified\">2024-01-01T00:00:00Z</meta>"),
        ] as $version => $opf) {
            [$copy, $package] = MetadataBooks::open($this->fixture, $opf);
            $model = $this->editor->read($copy, $package);
            $this->assertNull($model['series'], $version);
            $this->assertNull($model['series_index'], $version);

            // Sent back unchanged, the orphan stays and nothing is written
            $this->editor->write($copy, $package, self::input($model));
            $this->assertSame([], $copy->getWrittenNames(), $version);

            $result = $this->editor->write($copy, $package, self::input($model, ['series' => 'Foo', 'seriesIndex' => '3']));

            $written = file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH));
            $this->assertStringNotContainsString('7.0', $written, $version);
            $this->assertSame($version === 'EPUB 2' ? 1 : 0, substr_count($written, 'calibre:series_index'), $version);
            $this->assertSame(['Foo', '3'], [$result['series'], $result['series_index']], $version);
            $this->assertSame('3', $this->extract($copy)->seriesIndex, $version);
        }
    }

    public function testAnEpub3SeriesIsCreatedAsACollection(): void
    {
        $metadata = <<<XML
                <dc:identifier id="uid">x</dc:identifier>
                <dc:title>T</dc:title>
                <dc:language>en</dc:language>
                <meta property="dcterms:modified">2024-01-01T00:00:00Z</meta>
            XML;
        [$copy, $package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3($metadata));
        $model = $this->editor->read($copy, $package);

        $result = $this->editor->write($copy, $package, self::input($model, ['series' => 'Saga', 'seriesIndex' => '4.5', 'description' => 'New <b>text</b> & more']));

        $this->assertStringContainsString(
            "<dc:language>en</dc:language>\n    <dc:description>New &lt;b&gt;text&lt;/b&gt; &amp; more</dc:description>\n"
            . "    <meta property=\"dcterms:modified\">" . self::NOW . "</meta>\n"
            . "    <meta property=\"belongs-to-collection\" id=\"collection1\">Saga</meta>\n"
            . "    <meta refines=\"#collection1\" property=\"collection-type\">series</meta>\n"
            . "    <meta refines=\"#collection1\" property=\"group-position\">4.5</meta>\n  </metadata>",
            file_get_contents($copy->pathOf(MetadataBooks::OPF_PATH)),
        );
        $this->assertSame('Saga', $result['series']);
        $this->assertSame('4.5', $result['series_index']);
    }

    public function testWhatIsWrittenIsWhatTheLibraryReadsAtTheNextSave(): void
    {
        foreach ([MetadataBooks::epub3(), MetadataBooks::epub2()] as $opf) {
            [$copy, $package] = MetadataBooks::open($this->fixture, $opf);
            $model = $this->editor->read($copy, $package);
            $creators = array_reverse($model['creators']);
            $creators[] = ['index' => null, 'name' => 'Third Person', 'role' => 'aut', 'file_as' => null];
            $contributors = [...$model['contributors'], ['index' => null, 'name' => 'Ed Itor', 'role' => 'edt', 'file_as' => 'Itor, Ed']];

            $this->editor->write($copy, $package, self::input($model, [
                'title' => 'Round Trip',
                'creators' => $creators,
                'contributors' => $contributors,
                'languages' => [['index' => null, 'value' => 'it']],
                'publisher' => 'Editore',
                'date' => '2001-02-03',
                'identifiers' => [...array_map(self::identifier(...), $model['identifiers'])],
                'rights' => 'CC BY',
                'series' => 'Round Saga',
                'seriesIndex' => '7',
            ]));
            $metadata = $this->extract($copy);

            $this->assertSame('Round Trip', $metadata->title);
            $expected = [...array_map(
                static fn (array $person): array => ['name' => $person['name'], 'role' => $person['role'], 'file_as' => $person['file_as'], 'kind' => 'creator'],
                $creators,
            ), ['name' => 'Ed Itor', 'role' => 'edt', 'file_as' => 'Itor, Ed', 'kind' => 'contributor']];
            $this->assertSame($expected, array_map(static fn (EpubCreator $creator): array => $creator->toArray(), $metadata->creators));
            $this->assertSame('it', $metadata->language);
            $this->assertSame('Editore', $metadata->publisher);
            $this->assertSame('2001-02-03', $metadata->publication?->format('Y-m-d'));
            $this->assertSame('CC BY', $metadata->rights);
            $this->assertSame('Round Saga', $metadata->series);
            $this->assertSame('7', $metadata->seriesIndex);
            $this->assertSame($model['identifiers'][0]['value'], $metadata->identifier);
        }
    }

    /**
     * The input the editor page sends: the values it read, with some changed.
     *
     * @param array<string, mixed> $changes by property of EditorMetadataInput
     */
    private static function input(array $model, array $changes = []): EditorMetadataInput
    {
        return new EditorMetadataInput(...array_replace([
            'etag' => $model['etag'],
            'title' => $model['title'],
            'creators' => $model['creators'],
            'contributors' => $model['contributors'],
            'languages' => $model['languages'],
            'publisher' => $model['publisher'],
            'date' => $model['date'],
            'description' => $model['description'],
            'subjects' => $model['subjects'],
            'identifiers' => array_map(self::identifier(...), $model['identifiers']),
            'rights' => $model['rights'],
            'series' => $model['series'],
            'seriesIndex' => $model['series_index'],
        ], $changes));
    }

    /**
     * @return array{index: ?int, value: string, scheme: ?string}
     */
    private static function identifier(array $identifier): array
    {
        return ['index' => $identifier['index'], 'value' => $identifier['value'], 'scheme' => $identifier['scheme']];
    }

    /**
     * @return array<string, string> encryption.xml naming the font of the manifest, and the font
     */
    private static function obfuscatedFont(string $algorithm): array
    {
        return [
            EpubEncryption::PATH => '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#">'
                . '<enc:EncryptedData><enc:EncryptionMethod Algorithm="' . $algorithm . '"/>'
                . '<enc:CipherData><enc:CipherReference URI="OEBPS/Fonts/serif.otf"/></enc:CipherData></enc:EncryptedData></encryption>',
            'OEBPS/Fonts/serif.otf' => str_repeat("\x00\x01font", 200),
        ];
    }

    /**
     * The metadata of the book rebuilt from the working copy, as a Save reads them.
     */
    private function extract(EpubWorkingCopy $copy): \App\BooksBundle\Model\Epub\EpubMetadata
    {
        $temporary = (new EpubPacker())->pack($copy, $this->fixture->path('library/book.epub'));
        try {
            return (new EpubMetadataExtractor(new EpubPackageReader()))->extractFromFile($temporary);
        } finally {
            unlink($temporary);
        }
    }
}
