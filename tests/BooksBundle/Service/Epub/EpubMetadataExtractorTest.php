<?php

namespace App\Tests\BooksBundle\Service\Epub;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubCover;
use App\BooksBundle\Model\Epub\EpubCreator;
use App\BooksBundle\Model\Epub\EpubMetadata;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The metadata and the cover read from real .epub files built by EpubFixture, rule by rule of the class docblock of
 * EpubMetadataExtractor:
 * - EPUB 3: unique-identifier, title-type "main", roles / file-as / display-seq refinements, belongs-to-collection
 *   with its group-position, dcterms:modified, the "cover-image" property among other tokens;
 * - EPUB 2: opf:role and opf:file-as (also in a file that declares version 3), dates by opf:event, calibre:series;
 * - the cover chain: cover-image, meta "cover" by id then by href, the image of the guide cover page, the name
 *   heuristic; only raster images, and a rule whose image is missing lets the next one try;
 * - where the package document is (sub-folder, root, with a byte order mark), a package without metadata, and the
 *   files that are not readable EPUBs (EpubReadException);
 * - parseDay() and parseInstant().
 */
class EpubMetadataExtractorTest extends TestCase
{
    private EpubFixture $fixture;
    private EpubMetadataExtractor $extractor;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->extractor = new EpubMetadataExtractor(new EpubPackageReader());
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    /**
     * @param array<string, string> $entries
     */
    private function extract(string $opf, array $entries = [], string $opfPath = 'OEBPS/content.opf', string|false|null $container = null): EpubMetadata
    {
        return $this->extractor->extractFromFile($this->fixture->create($opf, $entries, opfPath: $opfPath, container: $container));
    }

    /**
     * @return list<array{name: string, role: ?string, file_as: ?string, kind: string}>
     */
    private static function people(EpubMetadata $metadata): array
    {
        return array_map(static fn (EpubCreator $creator): array => $creator->toArray(), $metadata->creators);
    }

    public function testEpub3Refinements(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <dc:identifier id="isbn">urn:isbn:9780000000001</dc:identifier>
                <dc:identifier id="pub-id">urn:uuid:11111111-2222-3333-4444-555555555555</dc:identifier>
                <dc:title id="t1">A Subtitle</dc:title>
                <meta refines="#t1" property="title-type">subtitle</meta>
                <dc:title id="t2">  The Main
                    Title </dc:title>
                <meta refines="#t2" property="title-type">main</meta>
                <dc:creator id="c1">Ito Illustrator</dc:creator>
                <meta refines="#c1" property="role" scheme="marc:relators">ill</meta>
                <meta refines="#c1" property="display-seq">2</meta>
                <dc:creator id="c2">Aki Author</dc:creator>
                <meta refines="#c2" property="role" scheme="marc:relators">aut</meta>
                <meta refines="#c2" property="file-as">Author, Aki</meta>
                <meta refines="#c2" property="display-seq">1</meta>
                <dc:creator id="c3">Bea Coauthor</dc:creator>
                <meta refines="#c3" property="role" scheme="marc:relators">AUT</meta>
                <dc:publisher>Fixture Press</dc:publisher>
                <dc:language>en</dc:language>
                <dc:rights>All rights reserved</dc:rights>
                <dc:date>2021-03-25T04:00:00+09:00</dc:date>
                <meta property="dcterms:modified">2020-10-04T07:40:25Z</meta>
                <meta property="belongs-to-collection" id="col">The Fixture Saga</meta>
                <meta refines="#col" property="collection-type">series</meta>
                <meta refines="#col" property="group-position">3</meta>
                XML,
            <<<XML
                <item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>
                <item id="img1" href="Images/front.jpg" media-type="image/jpeg" properties="svg cover-image  scripted"/>
                XML,
            attributes: 'unique-identifier="pub-id"',
        ), ['OEBPS/Images/front.jpg' => EpubFixture::JPEG, 'OEBPS/nav.xhtml' => '<html/>']);

        $this->assertSame('urn:uuid:11111111-2222-3333-4444-555555555555', $metadata->identifier, 'The unique-identifier, not the first one');
        $this->assertSame('The Main Title', $metadata->title, 'The title of type "main", whitespace collapsed');
        $this->assertSame([
            ['name' => 'Aki Author', 'role' => 'aut', 'file_as' => 'Author, Aki', 'kind' => 'creator'],
            ['name' => 'Ito Illustrator', 'role' => 'ill', 'file_as' => null, 'kind' => 'creator'],
            ['name' => 'Bea Coauthor', 'role' => 'aut', 'file_as' => null, 'kind' => 'creator'],
        ], self::people($metadata), 'By display-seq, then the ones without it in document order');
        $this->assertSame('Aki Author, Bea Coauthor', $metadata->getAuthors());
        $this->assertSame('Fixture Press', $metadata->publisher);
        $this->assertSame('en', $metadata->language);
        $this->assertSame('All rights reserved', $metadata->rights);
        $this->assertSame('2021-03-25', $metadata->publication?->format('Y-m-d'), 'The day as written');
        $this->assertSame('2020-10-04T07:40:25+00:00', $metadata->modified?->format(DATE_ATOM));
        $this->assertSame('The Fixture Saga', $metadata->series);
        $this->assertSame('3', $metadata->seriesIndex);
        $this->assertEquals(new EpubCover('OEBPS/Images/front.jpg', 'image/jpeg', EpubCover::SOURCE_COVER_IMAGE), $metadata->cover);
    }

    public function testEpub2OpfAttributesAndDatesByEvent(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <dc:identifier id="BookId" opf:scheme="uuid">urn:uuid:aaaa</dc:identifier>
                <dc:title>An EPUB 2 Book</dc:title>
                <dc:creator opf:role="ill" opf:file-as="Illustrator, Ito">Ito Illustrator</dc:creator>
                <dc:creator opf:role="aut" opf:file-as="Author, Aki">Aki Author</dc:creator>
                <dc:date opf:event="creation">2018-01-01</dc:date>
                <dc:date opf:event="modification">2020-10-04T07:40:25+09:00</dc:date>
                <dc:date opf:event="publication">2019-02-21</dc:date>
                <dc:date>2001-01-01</dc:date>
                <meta name="calibre:series" content="The Calibre Saga"/>
                <meta name="calibre:series_index" content="1.0"/>
                XML,
            version: '2.0',
            attributes: 'unique-identifier="BookId"',
        ));

        $this->assertSame('urn:uuid:aaaa', $metadata->identifier);
        $this->assertSame('An EPUB 2 Book', $metadata->title);
        $this->assertSame([
            ['name' => 'Ito Illustrator', 'role' => 'ill', 'file_as' => 'Illustrator, Ito', 'kind' => 'creator'],
            ['name' => 'Aki Author', 'role' => 'aut', 'file_as' => 'Author, Aki', 'kind' => 'creator'],
        ], self::people($metadata), 'Document order without display-seq');
        $this->assertSame('Aki Author', $metadata->getAuthors());
        $this->assertSame('2019-02-21', $metadata->publication?->format('Y-m-d'), 'The date of the "publication" event');
        $this->assertSame('2020-10-03T22:40:25+00:00', $metadata->modified?->format(DATE_ATOM), 'The "modification" event, in UTC');
        $this->assertSame('The Calibre Saga', $metadata->series);
        $this->assertSame('1', $metadata->seriesIndex, '"1.0" and "1" are the same volume');
        $this->assertNull($metadata->cover);
    }

    public function testADateWithoutEventIsThePublicationWhenNoEventNamesIt(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<dc:date opf:event="creation">2018-01-01</dc:date><dc:date>2019-02-21</dc:date>',
            version: '2.0',
        ));

        $this->assertSame('2019-02-21', $metadata->publication?->format('Y-m-d'));
        $this->assertNull($metadata->modified);
    }

    public function testOnlyAModificationDateIsNotAPublication(): void
    {
        $metadata = $this->extract(EpubFixture::opf('<dc:date opf:event="modification">2019-02-21</dc:date>', version: '2.0'));

        $this->assertNull($metadata->publication);
        $this->assertSame('2019-02-21T00:00:00+00:00', $metadata->modified?->format(DATE_ATOM));
    }

    public function testADateOfAnotherEventIsNeverThePublication(): void
    {
        $metadata = $this->extract(EpubFixture::opf('<dc:date opf:event="creation">2019-02-21</dc:date>', version: '2.0'));

        $this->assertNull($metadata->publication);
        $this->assertNull($metadata->modified);
    }

    public function testDctermsModifiedWinsOverTheModificationEvent(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<dc:date opf:event="modification">2019-02-21</dc:date><meta property="dcterms:modified">2022-05-06T07:08:09Z</meta>',
        ));

        $this->assertSame('2022-05-06T07:08:09+00:00', $metadata->modified?->format(DATE_ATOM));
    }

    public function testAnEpub3FileThatUsesOpfRole(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <dc:creator opf:role="trl" opf:file-as="Translator, Tia">Tia Translator</dc:creator>
                <dc:creator opf:role="aut" opf:file-as="Author, Aki">Aki Author</dc:creator>
                XML,
            version: '3.0',
        ));

        $this->assertSame([
            ['name' => 'Tia Translator', 'role' => 'trl', 'file_as' => 'Translator, Tia', 'kind' => 'creator'],
            ['name' => 'Aki Author', 'role' => 'aut', 'file_as' => 'Author, Aki', 'kind' => 'creator'],
        ], self::people($metadata));
        $this->assertSame('Aki Author', $metadata->getAuthors());
    }

    public function testSurnameCommaNameStaysOneCreator(): void
    {
        $metadata = $this->extract(EpubFixture::opf('<dc:creator>Sanderson, Brandon</dc:creator><dc:creator>Second Author</dc:creator>', version: '2.0'));

        $this->assertSame(['Sanderson, Brandon', 'Second Author'], array_column(self::people($metadata), 'name'));
        $this->assertSame('Sanderson, Brandon, Second Author', $metadata->getAuthors(), 'Without roles every creator is an author');
    }

    /**
     * Files of the dev library tag the same people twice: "Natsume Akatsuki and Kurone Mishima" plus "Kurone Mishima"
     * as authors, or the same dc:creator repeated.
     */
    public function testRepeatedAuthorsAreDeduplicated(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <dc:creator id="a1">Natsume Akatsuki and Kurone Mishima</dc:creator>
                <meta refines="#a1" property="role">aut</meta>
                <dc:creator id="a2">Kurone Mishima</dc:creator>
                <meta refines="#a2" property="role">aut</meta>
                <dc:creator id="a3">Natsume Akatsuki and Kurone Mishima</dc:creator>
                <meta refines="#a3" property="role">aut</meta>
                <dc:creator id="i1">Kurone Mishima</dc:creator>
                <meta refines="#i1" property="role">ill</meta>
                XML,
        ));

        $this->assertSame('Natsume Akatsuki and Kurone Mishima', $metadata->getAuthors());
        $this->assertSame([
            ['Natsume Akatsuki and Kurone Mishima', 'aut'],
            ['Kurone Mishima', 'aut'],
            ['Kurone Mishima', 'ill'],
        ], array_map(static fn (array $person): array => [$person['name'], $person['role']], self::people($metadata)), 'Only the exact repetition (same name and role) is dropped from the list');
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function authorNamesProvider(): iterable
    {
        yield 'same name twice, other case and spaces' => [['Daisuke Aizawa and Touzai', 'daisuke  AIZAWA and touzai'], 'Daisuke Aizawa and Touzai'];
        yield 'a part of a joint name' => [['Okina Baba and Tsukasa Kiryu', 'Tsukasa Kiryu'], 'Okina Baba and Tsukasa Kiryu'];
        yield 'parts joined by an ampersand' => [['A Writer & B Writer', 'B Writer', 'A Writer'], 'A Writer & B Writer'];
        yield 'a substring is not a part' => [['Kei Sazane', 'Kei'], 'Kei Sazane, Kei'];
        yield 'a comma is "Surname, Name", not two people' => [['Sanderson, Brandon', 'Brandon'], 'Sanderson, Brandon, Brandon'];
        yield 'two different authors' => [['Kumo Kagyu', 'Noboru Kannatuki'], 'Kumo Kagyu, Noboru Kannatuki'];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('authorNamesProvider')]
    public function testAuthorNames(array $names, ?string $expected): void
    {
        $metadata = new EpubMetadata(null, null, array_map(
            static fn (string $name): EpubCreator => new EpubCreator($name, 'aut'),
            $names,
        ), null, null, null, null, null, null, null, null);

        $this->assertSame($expected, $metadata->getAuthors());
    }

    public function testContributorsAreKeptButTheBookProducer(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <dc:contributor opf:role="bkp">calibre (7.0.0) [https://calibre-ebook.com]</dc:contributor>
                <dc:contributor opf:role="trl" opf:file-as="Translator, Tia">Tia Translator</dc:contributor>
                <dc:contributor id="k1">Eve Editor</dc:contributor>
                <meta refines="#k1" property="role">edt</meta>
                <dc:contributor id="k2">Sigil</dc:contributor>
                <meta refines="#k2" property="role">bkp</meta>
                <dc:creator>Aki Author</dc:creator>
                XML,
        ));

        $this->assertSame([
            ['name' => 'Aki Author', 'role' => null, 'file_as' => null, 'kind' => 'creator'],
            ['name' => 'Tia Translator', 'role' => 'trl', 'file_as' => 'Translator, Tia', 'kind' => 'contributor'],
            ['name' => 'Eve Editor', 'role' => 'edt', 'file_as' => null, 'kind' => 'contributor'],
        ], self::people($metadata), 'Creators first, then the contributors without "bkp"');
        $this->assertSame('Aki Author', $metadata->getAuthors(), 'A contributor is never an author');
    }

    public function testNoAuthorWhenEveryCreatorHasAnotherRole(): void
    {
        $metadata = $this->extract(EpubFixture::opf('<dc:creator opf:role="ill">Ito Illustrator</dc:creator><dc:contributor>Someone</dc:contributor>'));

        $this->assertNull($metadata->getAuthors());
        $this->assertCount(2, $metadata->creators);
    }

    public function testASetCollectionIsNotTheSeries(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <meta property="belongs-to-collection" id="set">The Complete Works</meta>
                <meta refines="#set" property="collection-type">set</meta>
                <meta refines="#set" property="group-position">12</meta>
                XML,
        ));

        $this->assertNull($metadata->series);
        $this->assertNull($metadata->seriesIndex);
    }

    public function testTheSeriesCollectionIsPickedAfterASet(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <meta property="belongs-to-collection" id="set">The Complete Works</meta>
                <meta refines="#set" property="collection-type">set</meta>
                <meta refines="#set" property="group-position">12</meta>
                <meta property="belongs-to-collection" id="ser">The Fixture Saga</meta>
                <meta refines="#ser" property="collection-type">series</meta>
                <meta refines="#ser" property="group-position">7.5</meta>
                <meta name="calibre:series" content="Ignored"/>
                <meta name="calibre:series_index" content="9"/>
                XML,
        ));

        $this->assertSame('The Fixture Saga', $metadata->series);
        $this->assertSame('7.5', $metadata->seriesIndex);
    }

    public function testACollectionWithoutTypeIsASeries(): void
    {
        $metadata = $this->extract(EpubFixture::opf('<meta property="belongs-to-collection">Untyped Saga</meta>'));

        $this->assertSame('Untyped Saga', $metadata->series);
        $this->assertNull($metadata->seriesIndex);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function seriesIndexes(): iterable
    {
        yield 'integer' => ['2', '2'];
        yield 'calibre decimal' => ['1.0', '1'];
        yield 'half volume' => ['7.5', '7.5'];
        yield 'two decimals' => ['3.25', '3.25'];
        yield 'zero' => ['0', '0'];
        yield 'text' => ['Volume 2', null];
        yield 'roman' => ['IV', null];
        yield 'empty' => ['', null];
        yield 'negative' => ['-1', null];
        yield 'too large for the column' => ['10000', null];
    }

    #[DataProvider('seriesIndexes')]
    public function testTheSeriesIndexOnlyWhenItIsANumber(string $index, ?string $expected): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            sprintf('<meta name="calibre:series" content="The Calibre Saga"/><meta name="calibre:series_index" content="%s"/>', $index),
            version: '2.0',
        ));

        $this->assertSame('The Calibre Saga', $metadata->series, 'The series stays without its index');
        $this->assertSame($expected, $metadata->seriesIndex);
    }

    public function testMetaCoverByManifestId(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="front-image"/>',
            '<item id="front-image" href="Images/front.png" media-type="image/png"/>',
            version: '2.0',
        ), ['OEBPS/Images/front.png' => EpubFixture::PNG]);

        $this->assertEquals(new EpubCover('OEBPS/Images/front.png', 'image/png', EpubCover::SOURCE_META), $metadata->cover);
    }

    public function testMetaCoverByHref(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="Images/front.png"/>',
            '<item id="x1" href="Images/front.png" media-type="image/png"/>',
            version: '2.0',
        ), ['OEBPS/Images/front.png' => EpubFixture::PNG]);

        $this->assertEquals(new EpubCover('OEBPS/Images/front.png', 'image/png', EpubCover::SOURCE_META), $metadata->cover);
    }

    public function testUrlEncodedCoverHref(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '',
            '<item id="x1" href="Images/My%20Front%20%231.jpg" media-type="image/jpeg" properties="cover-image"/>',
        ), ['OEBPS/Images/My Front #1.jpg' => EpubFixture::JPEG]);

        $this->assertSame('OEBPS/Images/My Front #1.jpg', $metadata->cover?->path);
    }

    public function testCoverReferencedWithAnotherLetterCase(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '',
            '<item id="x1" href="images/Front.JPG" media-type="image/jpeg" properties="cover-image"/>',
        ), ['OEBPS/Images/front.jpg' => EpubFixture::JPEG]);

        $this->assertSame('OEBPS/Images/front.jpg', $metadata->cover?->path, 'The name as stored in the archive');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function coverPages(): iterable
    {
        yield 'img' => ['<html><body><div><img alt="Cover" class="x" src="../Images/front.jpg"/></div><img src="../Images/other.jpg"/></body></html>'];
        yield 'svg image' => ['<html><body><svg xmlns:xlink="http://www.w3.org/1999/xlink"><image width="600" height="800" xlink:href="../Images/front.jpg"/></svg></body></html>'];
        yield 'not well-formed, encoded href' => ["<html><body><p><IMG SRC='../Images/front.jpg?x=1&amp;y=2'><br></body>"];
    }

    #[DataProvider('coverPages')]
    public function testFirstImageOfTheGuideCoverPage(string $page): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '',
            <<<XML
                <item id="page1" href="Text/titlepage.xhtml" media-type="application/xhtml+xml"/>
                <item id="img2" href="Images/other.jpg" media-type="image/jpeg"/>
                <item id="img1" href="Images/front.jpg" media-type="image/jpeg"/>
                XML,
            '<reference type="toc" title="Contents" href="Text/toc.xhtml"/><reference type="Cover" title="Cover" href="Text/titlepage.xhtml#top"/>',
            version: '2.0',
        ), [
            'OEBPS/Text/titlepage.xhtml' => $page,
            'OEBPS/Images/front.jpg' => EpubFixture::JPEG,
            'OEBPS/Images/other.jpg' => EpubFixture::JPEG,
        ]);

        $this->assertEquals(new EpubCover('OEBPS/Images/front.jpg', 'image/jpeg', EpubCover::SOURCE_GUIDE_PAGE), $metadata->cover);
    }

    public function testGuideCoverPageImageOutsideTheManifest(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '',
            '<item id="page1" href="titlepage.xhtml" media-type="application/xhtml+xml"/>',
            '<reference type="cover" href="titlepage.xhtml"/>',
            version: '2.0',
        ), [
            'OEBPS/titlepage.xhtml' => '<html><body><img src="front.webp"/></body></html>',
            'OEBPS/front.webp' => 'RIFF',
        ]);

        $this->assertEquals(new EpubCover('OEBPS/front.webp', 'image/webp', EpubCover::SOURCE_GUIDE_PAGE), $metadata->cover, 'The media type guessed from the extension');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function coverNames(): iterable
    {
        yield 'in the file name' => ['<item id="image0" href="Images/Book_COVER.jpg" media-type="image/jpeg"/>', 'OEBPS/Images/Book_COVER.jpg'];
        yield 'in the id' => ['<item id="my-cover" href="Images/0001.jpg" media-type="image/jpeg"/>', 'OEBPS/Images/0001.jpg'];
    }

    #[DataProvider('coverNames')]
    public function testNameHeuristic(string $item, string $path): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '',
            // A page named "cover" is not an image; an image in a folder named "cover" does not count either
            '<item id="coverpage" href="Text/cover.xhtml" media-type="application/xhtml+xml"/><item id="img9" href="cover/0009.jpg" media-type="image/jpeg"/>' . $item,
        ), ['OEBPS/Text/cover.xhtml' => '<html/>', 'OEBPS/cover/0009.jpg' => EpubFixture::JPEG, $path => EpubFixture::JPEG]);

        $this->assertEquals(new EpubCover($path, 'image/jpeg', EpubCover::SOURCE_NAME), $metadata->cover);
    }

    public function testAnSvgOnlyCoverIsNoCover(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="cover"/>',
            <<<XML
                <item id="cover" href="Images/cover.svg" media-type="image/svg+xml" properties="cover-image"/>
                <item id="page1" href="cover.xhtml" media-type="application/xhtml+xml"/>
                XML,
            '<reference type="cover" href="cover.xhtml"/>',
        ), [
            'OEBPS/Images/cover.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'OEBPS/cover.xhtml' => '<html><body><img src="Images/cover.svg"/></body></html>',
        ]);

        $this->assertNull($metadata->cover);
    }

    public function testAnSvgCoverImageLetsTheNextRuleFindARaster(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="raster"/>',
            <<<XML
                <item id="vector" href="Images/front.svg" media-type="image/svg+xml" properties="cover-image"/>
                <item id="raster" href="Images/front.gif" media-type="image/gif"/>
                XML,
        ), ['OEBPS/Images/front.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'OEBPS/Images/front.gif' => 'GIF89a']);

        $this->assertEquals(new EpubCover('OEBPS/Images/front.gif', 'image/gif', EpubCover::SOURCE_META), $metadata->cover);
    }

    public function testADanglingMetaCoverFallsThrough(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="no-such-item"/>',
            '<item id="image1" href="Images/cover.jpg" media-type="image/jpeg"/>',
            version: '2.0',
        ), ['OEBPS/Images/cover.jpg' => EpubFixture::JPEG]);

        $this->assertEquals(new EpubCover('OEBPS/Images/cover.jpg', 'image/jpeg', EpubCover::SOURCE_NAME), $metadata->cover);
    }

    public function testACoverMissingFromTheArchiveIsSkipped(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="ghost2"/>',
            <<<XML
                <item id="ghost1" href="Images/ghost1.jpg" media-type="image/jpeg" properties="cover-image"/>
                <item id="ghost2" href="Images/ghost2.jpg" media-type="image/jpeg"/>
                <item id="page1" href="titlepage.xhtml" media-type="application/xhtml+xml"/>
                <item id="real" href="Images/front.jpg" media-type="image/jpeg"/>
                XML,
            '<reference type="cover" href="titlepage.xhtml"/>',
        ), [
            'OEBPS/titlepage.xhtml' => '<html><body><img src="Images/front.jpg"/></body></html>',
            'OEBPS/Images/front.jpg' => EpubFixture::JPEG,
        ]);

        $this->assertEquals(new EpubCover('OEBPS/Images/front.jpg', 'image/jpeg', EpubCover::SOURCE_GUIDE_PAGE), $metadata->cover);
    }

    public function testNoCoverWhenEveryCandidateIsMissing(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<meta name="cover" content="cover"/>',
            '<item id="cover" href="Images/cover.jpg" media-type="image/jpeg" properties="cover-image"/>',
            '<reference type="cover" href="missing.xhtml"/>',
        ));

        $this->assertNull($metadata->cover);
    }

    public function testCoverWithoutMediaTypeIsRecognisedByItsExtension(): void
    {
        $metadata = $this->extract(EpubFixture::opf('', '<item id="x1" href="front.jpeg" media-type="" properties="cover-image"/>'), ['OEBPS/front.jpeg' => EpubFixture::JPEG]);

        $this->assertEquals(new EpubCover('OEBPS/front.jpeg', 'image/jpeg', EpubCover::SOURCE_COVER_IMAGE), $metadata->cover);
    }

    public function testPackageDocumentAtTheRoot(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<dc:title>At The Root</dc:title>',
            '<item id="x1" href="images/front.jpg" media-type="image/jpeg" properties="cover-image"/>',
        ), ['images/front.jpg' => EpubFixture::JPEG], 'content.opf');

        $this->assertSame('At The Root', $metadata->title);
        $this->assertSame('images/front.jpg', $metadata->cover?->path);
    }

    public function testPackageDocumentInANestedFolderWithParentReferences(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<dc:title>Nested</dc:title>',
            '<item id="x1" href="../../images/./front.jpg" media-type="image/jpeg" properties="cover-image"/>',
        ), ['EPUB/images/front.jpg' => EpubFixture::JPEG], 'EPUB/package/main/book.opf');

        $this->assertSame('Nested', $metadata->title);
        $this->assertSame('EPUB/images/front.jpg', $metadata->cover?->path);
    }

    public function testPackageDocumentWithAByteOrderMark(): void
    {
        $metadata = $this->extract("\xEF\xBB\xBF" . EpubFixture::opf('<dc:title>Títle with BOM — 本</dc:title>'));

        $this->assertSame('Títle with BOM — 本', $metadata->title);
    }

    public function testContainerWithAByteOrderMarkAndNoNamespace(): void
    {
        $container = "\xEF\xBB\xBF" . '<?xml version="1.0"?><container><rootfiles><rootfile full-path="OEBPS/content.opf"/></rootfiles></container>';
        $metadata = $this->extract(EpubFixture::opf('<dc:title>Loose Container</dc:title>'), container: $container);

        $this->assertSame('Loose Container', $metadata->title);
    }

    public function testOtherPrefixesAndAPackageWithoutNamespace(): void
    {
        $opf = <<<XML
            <?xml version="1.0"?>
            <package version="2.0" unique-identifier="id2">
              <metadata xmlns:dublin="http://purl.org/dc/elements/1.1/" xmlns:o="http://www.idpf.org/2007/opf">
                <dublin:identifier id="id1">first</dublin:identifier>
                <dublin:identifier id="id2">second</dublin:identifier>
                <dublin:title>Odd Prefixes</dublin:title>
                <dublin:creator o:role="aut">Aki Author</dublin:creator>
                <dublin:date o:event="publication">2010-05-06</dublin:date>
              </metadata>
              <manifest><item id="cover" href="c.png" media-type="image/png"/></manifest>
            </package>
            XML;
        $metadata = $this->extract($opf, ['OEBPS/c.png' => EpubFixture::PNG]);

        $this->assertSame('second', $metadata->identifier);
        $this->assertSame('Odd Prefixes', $metadata->title);
        $this->assertSame('Aki Author', $metadata->getAuthors());
        $this->assertSame('aut', $metadata->creators[0]->role);
        $this->assertSame('2010-05-06', $metadata->publication?->format('Y-m-d'));
        $this->assertSame('OEBPS/c.png', $metadata->cover?->path);
    }

    public function testPackageWithoutMetadata(): void
    {
        $opf = '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="2.0"><manifest><item id="cover" href="cover.png" media-type="image/png"/></manifest></package>';
        $metadata = $this->extract($opf, ['OEBPS/cover.png' => EpubFixture::PNG]);

        $this->assertNull($metadata->identifier);
        $this->assertNull($metadata->title);
        $this->assertSame([], $metadata->creators);
        $this->assertNull($metadata->getAuthors());
        $this->assertNull($metadata->publisher);
        $this->assertNull($metadata->language);
        $this->assertNull($metadata->rights);
        $this->assertNull($metadata->publication);
        $this->assertNull($metadata->modified);
        $this->assertNull($metadata->series);
        $this->assertNull($metadata->seriesIndex);
        $this->assertEquals(new EpubCover('OEBPS/cover.png', 'image/png', EpubCover::SOURCE_NAME), $metadata->cover, 'The cover does not need the metadata');
    }

    public function testEmptyElementsAreSkipped(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            <<<XML
                <dc:identifier>   </dc:identifier>
                <dc:identifier>real-id</dc:identifier>
                <dc:title/>
                <dc:title>Real Title</dc:title>
                <dc:creator> </dc:creator>
                <dc:publisher></dc:publisher>
                XML,
        ));

        $this->assertSame('real-id', $metadata->identifier);
        $this->assertSame('Real Title', $metadata->title);
        $this->assertSame([], $metadata->creators);
        $this->assertNull($metadata->publisher);
    }

    public function testLongTextIsCutToTheColumnLength(): void
    {
        $metadata = $this->extract(EpubFixture::opf('<dc:title>' . str_repeat('è', 300) . '</dc:title>'));

        $this->assertSame(str_repeat('è', 255), $metadata->title);
    }

    public function testMissingContainerIsNotAnEpub(): void
    {
        $this->expectException(EpubReadException::class);
        $this->expectExceptionMessage('container.xml');

        $this->extract(EpubFixture::opf('<dc:title>No Container</dc:title>'), container: false);
    }

    public function testContainerWithoutRootfileIsNotAnEpub(): void
    {
        $this->expectException(EpubReadException::class);

        $this->extract(EpubFixture::opf(), container: '<?xml version="1.0"?><container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles/></container>');
    }

    public function testMalformedContainerIsNotAnEpub(): void
    {
        $this->expectException(EpubReadException::class);

        $this->extract(EpubFixture::opf(), container: '<container><rootfiles>');
    }

    public function testPackageDocumentMissingFromTheArchive(): void
    {
        $this->expectException(EpubReadException::class);
        $this->expectExceptionMessage('OEBPS/missing.opf');

        $this->extract(EpubFixture::opf(), container: EpubFixture::container('OEBPS/missing.opf'));
    }

    public function testMalformedPackageDocumentIsNotAnEpub(): void
    {
        // No PHP warning either: the suite runs with --fail-on-warning
        $this->expectException(EpubReadException::class);
        $this->expectExceptionMessage('not well-formed');

        $this->extract('<?xml version="1.0"?><package><metadata><dc:title>Broken</metadata>');
    }

    public function testEmptyPackageDocumentIsNotAnEpub(): void
    {
        $this->expectException(EpubReadException::class);

        $this->extract('');
    }

    public function testAFileThatIsNotAZipIsNotAnEpub(): void
    {
        $this->expectException(EpubReadException::class);

        $this->extractor->extractFromFile($this->fixture->createFile('fake.epub', 'This is plain text, not a zip archive.'));
    }

    public function testAMissingFileIsNotAnEpub(): void
    {
        $this->expectException(EpubReadException::class);

        $this->extractor->extractFromFile($this->fixture->path('nothing.epub'));
    }

    public function testAnOversizedPackageDocumentIsRefused(): void
    {
        // Highly compressible: a few KiB in the file, more than the cap once inflated
        $opf = EpubFixture::opf('<dc:title>Bomb</dc:title><dc:description>' . str_repeat('A', EpubArchive::MAX_TEXT_BYTES) . '</dc:description>');
        $path = $this->fixture->create($opf);
        $this->assertLessThan(1024 * 1024, filesize($path));

        $this->expectException(EpubReadException::class);
        $this->expectExceptionMessage('too large');

        $this->extractor->extractFromFile($path);
    }

    public function testAnOversizedGuideCoverPageIsSkipped(): void
    {
        $metadata = $this->extract(EpubFixture::opf(
            '<dc:title>Huge Cover Page</dc:title>',
            '<item id="page1" href="titlepage.xhtml" media-type="application/xhtml+xml"/><item id="x1" href="front.jpg" media-type="image/jpeg"/>',
            '<reference type="cover" href="titlepage.xhtml"/>',
        ), [
            'OEBPS/titlepage.xhtml' => '<html><body><img src="front.jpg"/>' . str_repeat(' ', 2 * 1024 * 1024) . '</body></html>',
            'OEBPS/front.jpg' => EpubFixture::JPEG,
        ]);

        $this->assertSame('Huge Cover Page', $metadata->title);
        $this->assertNull($metadata->cover);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function days(): iterable
    {
        yield 'year' => ['2021', '2021-01-01'];
        yield 'year and one-digit month' => ['2021-3', '2021-03-01'];
        yield 'year and month' => ['2021-03', '2021-03-01'];
        yield 'one-digit month and day' => ['2017-6-10', '2017-06-10'];
        yield 'day' => ['2019-02-21', '2019-02-21'];
        yield 'surrounding whitespace' => [' 2019-02-21 ', '2019-02-21'];
        yield 'leap day' => ['2020-02-29', '2020-02-29'];
        yield 'impossible day' => ['2021-02-30', null];
        yield 'impossible month' => ['2021-13-01', null];
        yield 'calibre unknown date' => ['0101-01-01T00:00:00+00:00', null];
        yield 'the day as written, not converted' => ['2021-04-20T00:00:00+09:00', '2021-04-20'];
        yield 'late evening west of UTC' => ['2021-04-20T23:30:00-08:00', '2021-04-20'];
        yield 'UTC instant' => ['2021-04-20T23:59:59Z', '2021-04-20'];
        yield 'text' => ['Spring 2021', null];
        yield 'digits glued to text' => ['20210420', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('days')]
    public function testParseDay(?string $value, ?string $expected): void
    {
        $day = EpubMetadataExtractor::parseDay($value);

        $this->assertSame($expected, $day?->format('Y-m-d'));
        if ($day !== null) {
            $this->assertSame('00:00:00', $day->format('H:i:s'));
        }
    }

    public function testParseDayDoesNotDependOnTheDefaultTimezone(): void
    {
        $previous = date_default_timezone_get();
        try {
            foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'UTC'] as $timezone) {
                date_default_timezone_set($timezone);
                $this->assertSame('2021-04-20', EpubMetadataExtractor::parseDay('2021-04-20T00:00:00+09:00')?->format('Y-m-d'), $timezone);
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function instants(): iterable
    {
        yield 'offset converted to UTC' => ['2020-10-04T07:40:25+09:00', '2020-10-03 22:40:25'];
        yield 'UTC' => ['2020-10-04T07:40:25Z', '2020-10-04 07:40:25'];
        yield 'no time zone is UTC' => ['2020-10-04T07:40:25', '2020-10-04 07:40:25'];
        yield 'offset without colon' => ['2020-10-04T07:40:25-0500', '2020-10-04 12:40:25'];
        yield 'fraction of a second' => ['2020-10-04T07:40:25.123456Z', '2020-10-04 07:40:25'];
        yield 'no seconds' => ['2020-10-04T07:40Z', '2020-10-04 07:40:00'];
        yield 'space separator' => ['2020-10-04 07:40:25', '2020-10-04 07:40:25'];
        yield 'surrounding whitespace' => [" 2020-10-04T07:40:25Z\n", '2020-10-04 07:40:25'];
        yield 'day is midnight UTC' => ['2019-02-21', '2019-02-21 00:00:00'];
        yield 'year is midnight UTC of its first day' => ['2019', '2019-01-01 00:00:00'];
        yield 'calibre unknown date' => ['0101-01-01T00:00:00+00:00', null];
        yield 'impossible day' => ['2021-02-30', null];
        yield 'impossible day with a time' => ['2021-02-30T10:00:00Z', null];
        yield 'impossible time' => ['2021-02-20T25:61:00Z', null];
        yield 'text' => ['yesterday', null];
        yield 'empty' => ['', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('instants')]
    public function testParseInstant(?string $value, ?string $expected): void
    {
        $instant = EpubMetadataExtractor::parseInstant($value);

        $this->assertSame($expected, $instant?->format('Y-m-d H:i:s'));
        if ($instant !== null) {
            $this->assertSame(0, $instant->getOffset(), 'In UTC');
        }
    }

    public function testParseInstantDoesNotDependOnTheDefaultTimezone(): void
    {
        $previous = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Tokyo');
            $this->assertSame('2019-02-21T00:00:00+00:00', EpubMetadataExtractor::parseInstant('2019-02-21')?->format(DATE_ATOM));
            $this->assertSame('2020-10-04T07:40:25+00:00', EpubMetadataExtractor::parseInstant('2020-10-04T07:40:25')?->format(DATE_ATOM));
        } finally {
            date_default_timezone_set($previous);
        }
    }
}
