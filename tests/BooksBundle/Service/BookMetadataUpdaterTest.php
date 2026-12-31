<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookMetadataUpdater;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\Types;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\TestCase;

/**
 * The metadata of a book written from its file, with the real locator and extractor on a temporary library:
 * - update() creates and fills the BookMetadata of a new book and returns every field that changed, as text;
 * - a second update() of an unchanged file changes nothing, also for a "7.5" series index stored as "7.50";
 * - the cached thumbnails are removed when the cover changed or with $refreshCover, only for a book that has an id;
 * - preview() returns the same differences and touches neither the entity nor the thumbnails;
 * - values as the database gives them back (JSON object keys in another order, DATE and DATETIME columns read by
 *   their Doctrine types) are not differences;
 * - files that cannot be read are reported with the three exceptions the callers handle.
 */
class BookMetadataUpdaterTest extends TestCase
{
    private const string URL = '/Saga/Vol 1.epub';

    private EpubFixture $fixture;
    private Library $library;
    private BookMetadataUpdater $updater;

    /** @var list<array{mixed, mixed}> arguments of CacheManager::remove() */
    private array $removed = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->getDir());

        $cacheManager = $this->createStub(CacheManager::class);
        $cacheManager->method('remove')->willReturnCallback(function (mixed $paths = null, mixed $filters = null): void {
            $this->removed[] = [$paths, $filters];
        });
        $this->updater = new BookMetadataUpdater(new EpubMetadataExtractor(new EpubPackageReader()), new BookFileLocator(), $cacheManager);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function book(?int $id = 7): Book
    {
        $book = (new Book())->setUrl(self::URL)->setLibrary($this->library);
        if ($id !== null) {
            (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);
        }

        return $book;
    }

    private function writeEpub(string $title = 'The Main Title', ?string $cover = EpubFixture::PNG, string $seriesIndex = '7.5'): void
    {
        $this->fixture->create(EpubFixture::opf(
            <<<XML
                <dc:identifier id="pub-id">urn:uuid:1234</dc:identifier>
                <dc:title>{$title}</dc:title>
                <dc:creator id="c1">Aki Author</dc:creator>
                <meta refines="#c1" property="role">aut</meta>
                <meta refines="#c1" property="file-as">Author, Aki</meta>
                <dc:contributor opf:role="trl">Tia Translator</dc:contributor>
                <dc:publisher>Fixture Press</dc:publisher>
                <dc:language>en</dc:language>
                <dc:rights>All rights reserved</dc:rights>
                <dc:date>2019-02-21</dc:date>
                <meta property="dcterms:modified">2020-10-04T07:40:25+09:00</meta>
                <meta property="belongs-to-collection" id="col">The Fixture Saga</meta>
                <meta refines="#col" property="group-position">{$seriesIndex}</meta>
                XML,
            $cover === null ? '' : '<item id="img1" href="Images/front.png" media-type="image/png" properties="cover-image"/>',
            attributes: 'unique-identifier="pub-id"',
        ), $cover === null ? [] : ['OEBPS/Images/front.png' => $cover], ltrim(self::URL, '/'));
    }

    /**
     * Values too long for their column must not make the flush fail (MySQL strict mode): the authors text is cut,
     * a cover entry name longer than 255 characters is not stored but the book keeps its cover.
     */
    public function testValuesTooLongForTheirColumnAreNotStored(): void
    {
        $creators = '';
        for ($i = 1; $i <= 40; ++$i) {
            $creators .= sprintf('<dc:creator id="a%1$d">Author Number %1$02d</dc:creator><meta refines="#a%1$d" property="role">aut</meta>', $i);
        }
        $longName = 'Images/' . str_repeat('a', 260) . '.png';
        $this->fixture->create(
            EpubFixture::opf($creators, '<item id="img" href="' . $longName . '" media-type="image/png" properties="cover-image"/>'),
            ['OEBPS/' . $longName => EpubFixture::PNG],
            ltrim(self::URL, '/'),
        );
        $book = $this->book();

        $this->updater->update($book);

        $metadata = $book->getBookMetadata();
        $this->assertSame(255, mb_strlen((string) $metadata->getCreator()));
        $this->assertCount(40, $metadata->getCreators(), 'The full list stays in creators');
        $this->assertTrue($metadata->hasCover());
        $this->assertNull($metadata->getCoverPath());
        $this->assertNull($metadata->getCoverVersion());
        $this->assertSame([], $this->updater->update($book), 'A second read changes nothing');
    }

    public function testUpdateFillsTheMetadataOfANewBook(): void
    {
        $this->writeEpub();
        $book = $this->book(null);

        $changes = $this->updater->update($book);

        $metadata = $book->getBookMetadata();
        $this->assertInstanceOf(BookMetadata::class, $metadata);
        $this->assertSame($book, $metadata->getBook());
        $this->assertSame('urn:uuid:1234', $metadata->getIdentifier());
        $this->assertSame('The Main Title', $metadata->getTitle());
        $this->assertSame('Aki Author', $metadata->getCreator());
        $this->assertSame([
            ['name' => 'Aki Author', 'role' => 'aut', 'file_as' => 'Author, Aki', 'kind' => 'creator'],
            ['name' => 'Tia Translator', 'role' => 'trl', 'file_as' => null, 'kind' => 'contributor'],
        ], $metadata->getCreators());
        $this->assertSame('Fixture Press', $metadata->getPublisher());
        $this->assertSame('en', $metadata->getLanguage());
        $this->assertSame('All rights reserved', $metadata->getRights());
        $this->assertSame('2019-02-21', $metadata->getPublication()?->format('Y-m-d'));
        $this->assertSame('2020-10-03T22:40:25+00:00', $metadata->getModified()?->format(DATE_ATOM));
        $this->assertSame('The Fixture Saga', $metadata->getSeries());
        $this->assertSame('7.50', $metadata->getSeriesIndex(), 'As the DECIMAL(6,2) column gives it back');
        $this->assertTrue($metadata->hasCover());
        $this->assertSame('OEBPS/Images/front.png', $metadata->getCoverPath());
        $this->assertSame(sprintf('%08x', crc32(EpubFixture::PNG)), $metadata->getCoverVersion());

        $this->assertSame(BookMetadataUpdater::FIELDS, array_keys($changes), 'Every field, in the order of FIELDS');
        $this->assertSame(array_fill(0, count($changes), null), array_column($changes, 'old'));
        $this->assertSame(['old' => null, 'new' => 'The Main Title'], $changes['title']);
        $this->assertSame('2019-02-21', $changes['publication']['new']);
        $this->assertSame('2020-10-03T22:40:25Z', $changes['modified']['new']);
        $this->assertSame('7.50', $changes['series_index']['new']);
        $this->assertSame('OEBPS/Images/front.png (' . sprintf('%08x', crc32(EpubFixture::PNG)) . ')', $changes['cover']['new']);
        $this->assertSame(
            '[{"name":"Aki Author","role":"aut","file_as":"Author, Aki","kind":"creator"},{"name":"Tia Translator","role":"trl","file_as":null,"kind":"contributor"}]',
            $changes['creators']['new'],
        );

        $this->assertSame([], $this->removed, 'A book that is not saved yet has no thumbnails');
    }

    public function testASecondUpdateOfAnUnchangedFileChangesNothing(): void
    {
        $this->writeEpub();
        $book = $this->book();

        $this->assertNotSame([], $this->updater->update($book));
        $this->assertSame([['7', ['books_thumb', 'books_cover']]], $this->removed, 'The cover is new: the thumbnails of book 7 are removed');
        $metadata = $book->getBookMetadata();

        $this->assertSame([], $this->updater->update($book));
        $this->assertSame($metadata, $book->getBookMetadata(), 'The same BookMetadata is kept');
        $this->assertSame('7.50', $metadata?->getSeriesIndex(), '"7.5" in the file is not a change of "7.50"');
        $this->assertCount(1, $this->removed, 'An unchanged cover keeps its thumbnails');
    }

    public function testAnIntegerSeriesIndexIsStoredWithTwoDecimals(): void
    {
        $this->writeEpub(seriesIndex: '3');
        $book = $this->book();

        $this->updater->update($book);

        $this->assertSame('3.00', $book->getBookMetadata()?->getSeriesIndex());
        $this->assertSame([], $this->updater->update($book));
    }

    public function testCreatorsReadBackWithTheirKeysInAnotherOrderAreNotAChange(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $metadata = $book->getBookMetadata();
        $this->assertNotNull($metadata);

        // A native MySQL JSON column does not keep the order of the keys of an object: it gives them back sorted
        // by length, then alphabetically ("kind", "name", "role", "file_as")
        $metadata->setCreators(array_map(
            static fn (array $creator): array => ['kind' => $creator['kind'], 'name' => $creator['name'], 'role' => $creator['role'], 'file_as' => $creator['file_as']],
            $metadata->getCreators() ?? [],
        ));

        $this->assertSame([], $this->updater->preview($book), 'The same creators are not a difference');
        $this->assertSame([], $this->updater->update($book));
    }

    public function testDatesReadBackByTheirDoctrineTypesAreNotAChange(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $metadata = $book->getBookMetadata();
        $this->assertNotNull($metadata);

        $platform = new MySQLPlatform();
        $date = new DateImmutableType();
        $dateTime = new WallClockDateTimeImmutableType();
        $storedPublication = $date->convertToDatabaseValue($metadata->getPublication(), $platform);
        $storedModified = $dateTime->convertToDatabaseValue($metadata->getModified(), $platform);
        $this->assertSame('2019-02-21', $storedPublication);
        $this->assertSame('2020-10-03 22:40:25', $storedModified, 'The UTC wall-clock time');

        $metadata->setPublication($date->convertToPHPValue($storedPublication, $platform));
        $metadata->setModified($dateTime->convertToPHPValue($storedModified, $platform));

        $this->assertSame('2020-10-03T22:40:25+00:00', $metadata->getModified()?->format(DATE_ATOM), 'The same instant after the round trip');
        $this->assertSame([], $this->updater->update($book));
    }

    public function testOnlyTheChangedFieldsAreReturned(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $this->removed = [];

        $this->writeEpub(title: 'A New Title', seriesIndex: '8');
        $changes = $this->updater->update($book);

        $this->assertSame([
            'title' => ['old' => 'The Main Title', 'new' => 'A New Title'],
            'series_index' => ['old' => '7.50', 'new' => '8.00'],
        ], $changes);
        $this->assertSame('A New Title', $book->getBookMetadata()?->getTitle());
        $this->assertSame([], $this->removed, 'The cover did not change');
    }

    public function testAChangedCoverRemovesTheThumbnails(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $this->removed = [];

        // Same entry, other bytes
        $this->writeEpub(cover: EpubFixture::PNG . 'changed');
        $changes = $this->updater->update($book);

        $this->assertSame(['cover'], array_keys($changes));
        $this->assertSame('OEBPS/Images/front.png (' . sprintf('%08x', crc32(EpubFixture::PNG)) . ')', $changes['cover']['old']);
        $this->assertSame('OEBPS/Images/front.png (' . sprintf('%08x', crc32(EpubFixture::PNG . 'changed')) . ')', $changes['cover']['new']);
        $this->assertSame(sprintf('%08x', crc32(EpubFixture::PNG . 'changed')), $book->getBookMetadata()?->getCoverVersion());
        $this->assertSame([['7', ['books_thumb', 'books_cover']]], $this->removed);
    }

    public function testARemovedCoverClearsTheCoverEntry(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $this->removed = [];

        $this->writeEpub(cover: null);
        $changes = $this->updater->update($book);

        $this->assertSame(['cover'], array_keys($changes));
        $this->assertNull($changes['cover']['new']);
        $metadata = $book->getBookMetadata();
        $this->assertFalse($metadata?->hasCover());
        $this->assertNull($metadata?->getCoverPath());
        $this->assertNull($metadata?->getCoverVersion());
        $this->assertSame([['7', ['books_thumb', 'books_cover']]], $this->removed);
    }

    public function testRefreshCoverRemovesTheThumbnailsOfAnUnchangedCover(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $this->removed = [];

        $this->assertSame([], $this->updater->update($book, refreshCover: true));
        $this->assertSame([['7', ['books_thumb', 'books_cover']]], $this->removed);
    }

    public function testRefreshCoverOfABookWithoutIdRemovesNothing(): void
    {
        $this->writeEpub();

        $this->updater->update($this->book(null), refreshCover: true);

        $this->assertSame([], $this->removed);
    }

    public function testPreviewOfANewBookLeavesItWithoutMetadata(): void
    {
        $this->writeEpub();
        $book = $this->book();

        $changes = $this->updater->preview($book);

        $this->assertSame(BookMetadataUpdater::FIELDS, array_keys($changes));
        $this->assertSame('The Main Title', $changes['title']['new']);
        $this->assertNull($book->getBookMetadata());
        $this->assertSame([], $this->removed);
    }

    public function testPreviewLeavesTheEntityUntouched(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $this->removed = [];
        $metadata = $book->getBookMetadata();
        $before = clone $metadata;

        $this->assertSame([], $this->updater->preview($book), 'Nothing to change yet');

        $this->writeEpub(title: 'A New Title', cover: EpubFixture::PNG . 'changed', seriesIndex: '8');
        $changes = $this->updater->preview($book);

        $this->assertSame(['title', 'series_index', 'cover'], array_keys($changes));
        $this->assertSame(['old' => 'The Main Title', 'new' => 'A New Title'], $changes['title']);
        $this->assertSame($metadata, $book->getBookMetadata());
        $this->assertEquals($before, $metadata, 'No field of the entity changed');
        $this->assertSame('The Main Title', $metadata->getTitle());
        $this->assertSame('7.50', $metadata->getSeriesIndex());
        $this->assertSame(sprintf('%08x', crc32(EpubFixture::PNG)), $metadata->getCoverVersion());
        $this->assertSame([], $this->removed, 'The thumbnails stay');

        $this->assertSame($changes, $this->updater->update($book), 'update() then changes exactly what preview() announced');
    }

    public function testAFileThatIsNotAnEpubIsReported(): void
    {
        $this->fixture->createFile(self::URL, 'This is plain text, not a zip archive.');
        $book = $this->book();

        try {
            $this->updater->update($book);
            $this->fail('A file that is not an EPUB must be reported.');
        } catch (EpubReadException) {
        }
        $this->assertSame([], $this->removed);
    }

    public function testAMissingFileIsReported(): void
    {
        $this->expectException(BookFileNotFoundException::class);

        $this->updater->update($this->book());
    }

    public function testATraversalUrlIsReported(): void
    {
        $this->expectException(InvalidBookPathException::class);

        $this->updater->preview($this->book()->setUrl('/../etc/passwd'));
    }

    public function testAFailedUpdateKeepsTheStoredValues(): void
    {
        $this->writeEpub();
        $book = $this->book();
        $this->updater->update($book);
        $before = clone $book->getBookMetadata();

        $this->fixture->createFile(self::URL, 'This is plain text, not a zip archive.');
        try {
            $this->updater->update($book);
            $this->fail('A file that is not an EPUB must be reported.');
        } catch (EpubReadException) {
        }

        $this->assertEquals($before, $book->getBookMetadata());
    }
}
