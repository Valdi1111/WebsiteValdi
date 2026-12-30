<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookCoverLoader;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Epub\EpubMetadataExtractor;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\BooksBundle\Service\Metadata\CoverStore;
use App\Tests\BooksBundle\Epub\EpubFixture;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The LiipImagine loader of the book covers, on real .epub files:
 * - the media type and the format come from the bytes of the image, whatever the manifest declares;
 * - bytes that are not a JPEG, PNG, GIF or WebP image are never served (NotLoadableException);
 * - the cover entry stored in BookMetadata is used, and the cover is looked for again when there is none or the
 *   file no longer has it;
 * - an unknown book, a missing or unreadable file and a book without a cover are "not loadable";
 * - the cover of a shelf that is stored (CoverStore) is served by its path.
 */
class BookCoverLoaderTest extends TestCase
{
    private const string GIF = "GIF89a\x01\0\x01\0\x80\0\0\0\0\0\xFF\xFF\xFF!\xF9\x04\x01\0\0\0\0,\0\0\0\0\x01\0\x01\0\0\x02\x02D\x01\0;";

    private EpubFixture $fixture;
    private Library $library;

    /** @var array<int, Book> */
    private array $books = [];

    /** @var list<mixed> ids asked to the repository */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->library = (new Library())->setName('Test library')->setBasePath($this->fixture->getDir());
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    private function loader(): BookCoverLoader
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('find')->willReturnCallback(function (mixed $id): ?Book {
            $this->asked[] = $id;

            return $this->books[$id] ?? null;
        });

        return new BookCoverLoader($repository, new BookFileLocator(), new EpubMetadataExtractor(new EpubPackageReader()), $this->covers());
    }

    private function covers(): CoverStore
    {
        return new CoverStore($this->fixture->path('covers'), $this->createStub(CacheManager::class));
    }

    public function testTheCoverThatAnAdminChoseForAShelf(): void
    {
        $this->covers()->write('shelves/7/0123456789abcdef', 'a JPEG');

        $binary = $this->loader()->find('shelves/7/0123456789abcdef');

        $this->assertSame(['a JPEG', 'image/jpeg', 'jpg'], [$binary->getContent(), $binary->getMimeType(), $binary->getFormat()]);
        $this->assertSame([], $this->asked, 'No book is looked for');

        $this->expectException(NotLoadableException::class);
        $this->loader()->find('shelves/7/fedcba9876543210');
    }

    /**
     * Registers book 7 on an EPUB whose manifest has one cover-image item.
     *
     * @param array<string, string> $entries
     */
    private function book(string $href, string $mediaType, array $entries, ?string $storedCoverPath = null): Book
    {
        $this->fixture->create(
            EpubFixture::opf('<dc:title>Covers</dc:title>', sprintf('<item id="img1" href="%s" media-type="%s" properties="cover-image"/>', $href, $mediaType)),
            $entries,
        );
        $book = (new Book())->setUrl('/book.epub')->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 7);
        if ($storedCoverPath !== null) {
            $book->setBookMetadata((new BookMetadata())->setCoverEntry($storedCoverPath, '00000000'));
        }

        return $this->books[7] = $book;
    }

    public function testAPngDeclaredAsJpegIsServedAsPng(): void
    {
        $this->book('Images/front.jpg', 'image/jpeg', ['OEBPS/Images/front.jpg' => EpubFixture::PNG]);

        $binary = $this->loader()->find('7');

        $this->assertSame('image/png', $binary->getMimeType());
        $this->assertSame('png', $binary->getFormat());
        $this->assertSame(EpubFixture::PNG, $binary->getContent());
        $this->assertSame([7], $this->asked, 'The "path" is the book id');
    }

    public function testAGifIsServedAsGif(): void
    {
        $this->book('Images/front.gif', 'image/gif', ['OEBPS/Images/front.gif' => self::GIF]);

        $binary = $this->loader()->find(7);

        $this->assertSame('image/gif', $binary->getMimeType());
        $this->assertSame('gif', $binary->getFormat());
    }

    public function testAJpegIsServedWithTheJpgFormat(): void
    {
        $this->book('Images/front.png', 'image/png', ['OEBPS/Images/front.png' => EpubFixture::JPEG]);

        $binary = $this->loader()->find('7');

        $this->assertSame('image/jpeg', $binary->getMimeType());
        $this->assertSame('jpg', $binary->getFormat());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notImages(): iterable
    {
        yield 'HTML with a script' => ['<html><body><script>alert(1)</script></body></html>'];
        yield 'SVG' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>'];
        yield 'plain text' => ['This is not an image.'];
        yield 'empty' => [''];
    }

    #[DataProvider('notImages')]
    public function testANonImageEntryDeclaredAsImageIsNotLoadable(string $content): void
    {
        $this->book('Images/front.jpg', 'image/jpeg', ['OEBPS/Images/front.jpg' => $content]);

        $this->expectException(NotLoadableException::class);

        $this->loader()->find('7');
    }

    public function testAStoredNonImageEntryIsNotLoadable(): void
    {
        // The stored entry is trusted no more than the manifest
        $this->book('Images/front.png', 'image/png', [
            'OEBPS/Images/front.png' => EpubFixture::PNG,
            'OEBPS/Text/page.xhtml' => '<html><body><script>alert(1)</script></body></html>',
        ], 'OEBPS/Text/page.xhtml');

        $this->expectException(NotLoadableException::class);

        $this->loader()->find('7');
    }

    public function testTheStoredCoverEntryIsServed(): void
    {
        // The stored entry is not the one the rules would find now
        $this->book('Images/front.png', 'image/png', [
            'OEBPS/Images/front.png' => EpubFixture::PNG,
            'OEBPS/Images/stored.gif' => self::GIF,
        ], 'OEBPS/Images/stored.gif');

        $this->assertSame(self::GIF, $this->loader()->find('7')->getContent());
    }

    public function testTheCoverIsFoundAgainWhenTheStoredEntryIsGone(): void
    {
        $this->book('Images/front.png', 'image/png', ['OEBPS/Images/front.png' => EpubFixture::PNG], 'OEBPS/Images/old-cover.jpg');

        $binary = $this->loader()->find('7');

        $this->assertSame(EpubFixture::PNG, $binary->getContent());
        $this->assertSame('image/png', $binary->getMimeType());
    }

    public function testTheCoverIsFoundWhenTheMetadataStoreNoEntry(): void
    {
        $book = $this->book('Images/front.png', 'image/png', ['OEBPS/Images/front.png' => EpubFixture::PNG]);
        $book->setBookMetadata(new BookMetadata());

        $this->assertSame(EpubFixture::PNG, $this->loader()->find('7')->getContent());
    }

    public function testAnUnknownBookIsNotLoadable(): void
    {
        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessage('"99"');

        $this->loader()->find('99');
    }

    public function testABookWithoutCoverIsNotLoadable(): void
    {
        $this->book('Images/front.png', 'image/png', []);

        $this->expectException(NotLoadableException::class);
        $this->expectExceptionMessage('no cover');

        $this->loader()->find('7');
    }

    public function testAMissingFileIsNotLoadable(): void
    {
        $this->book('Images/front.png', 'image/png', ['OEBPS/Images/front.png' => EpubFixture::PNG])->setUrl('/gone.epub');

        $this->expectException(NotLoadableException::class);

        $this->loader()->find('7');
    }

    public function testAFileThatIsNotAnEpubIsNotLoadable(): void
    {
        $this->book('Images/front.png', 'image/png', []);
        $this->fixture->createFile('book.epub', 'This is plain text, not a zip archive.');

        $this->expectException(NotLoadableException::class);

        $this->loader()->find('7');
    }

    public function testAnEpubWithoutPackageDocumentIsNotLoadable(): void
    {
        $this->book('Images/front.png', 'image/png', []);
        $this->fixture->create('<package', container: false);

        $this->expectException(NotLoadableException::class);

        $this->loader()->find('7');
    }

    public function testABookWithATraversalUrlIsNotLoadable(): void
    {
        $this->book('Images/front.png', 'image/png', ['OEBPS/Images/front.png' => EpubFixture::PNG])->setUrl('/../book.epub');

        $this->expectException(NotLoadableException::class);

        $this->loader()->find('7');
    }
}
