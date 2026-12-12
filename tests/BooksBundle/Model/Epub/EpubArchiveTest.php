<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * Read-only access to the entries of an .epub: exact names first then another letter case, null for a missing entry,
 * the size cap checked on the declared uncompressed size, and the CRC that tells a changed entry.
 */
class EpubArchiveTest extends TestCase
{
    private EpubFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    /**
     * @param array<string, string> $entries
     */
    private function open(array $entries): EpubArchive
    {
        return EpubArchive::open($this->fixture->create(EpubFixture::opf(), $entries));
    }

    public function testReadsAnEntry(): void
    {
        $archive = $this->open(['OEBPS/Text/page.xhtml' => '<html/>']);

        $this->assertSame($this->fixture->path('book.epub'), $archive->getPath());
        $this->assertTrue($archive->has('OEBPS/Text/page.xhtml'));
        $this->assertSame('<html/>', $archive->read('OEBPS/Text/page.xhtml'));
        $this->assertSame('application/epub+zip', $archive->read('mimetype'));
        $archive->close();
    }

    public function testAMissingEntryIsNull(): void
    {
        $archive = $this->open([]);

        $this->assertFalse($archive->has('OEBPS/nothing.xhtml'));
        $this->assertNull($archive->read('OEBPS/nothing.xhtml'));
        $this->assertNull($archive->getCrc('OEBPS/nothing.xhtml'));
        $this->assertNull($archive->getRealName('OEBPS/nothing.xhtml'));
        $this->assertFalse($archive->has(''));
        $this->assertNull($archive->read(''));
        $archive->close();
    }

    public function testFallsBackToAnotherLetterCase(): void
    {
        $archive = $this->open(['OEBPS/Images/Cover.JPG' => 'upper']);

        $this->assertTrue($archive->has('oebps/images/cover.jpg'));
        $this->assertSame('upper', $archive->read('oebps/images/cover.jpg'));
        $this->assertSame('OEBPS/Images/Cover.JPG', $archive->getRealName('oebps/images/cover.jpg'));
        $archive->close();
    }

    public function testTheExactNameWinsOverAnotherLetterCase(): void
    {
        $archive = $this->open(['OEBPS/a.txt' => 'lower', 'OEBPS/A.txt' => 'upper']);

        $this->assertSame('lower', $archive->read('OEBPS/a.txt'));
        $this->assertSame('upper', $archive->read('OEBPS/A.txt'));
        $this->assertSame('OEBPS/A.txt', $archive->getRealName('OEBPS/A.txt'));
        $archive->close();
    }

    public function testAnEntryLargerThanTheCapIsRefused(): void
    {
        $archive = $this->open(['OEBPS/big.txt' => str_repeat('A', 1025), 'OEBPS/fits.txt' => str_repeat('A', 1024)]);

        $this->assertSame(1024, strlen((string) $archive->read('OEBPS/fits.txt', 1024)), 'The cap itself is allowed');
        try {
            $archive->read('OEBPS/big.txt', 1024);
            $this->fail('An entry over the cap must be refused.');
        } catch (EpubReadException $e) {
            $this->assertStringContainsString('too large', $e->getMessage());
            $this->assertStringContainsString('OEBPS/big.txt', $e->getMessage());
        } finally {
            $archive->close();
        }
    }

    public function testTheCrcChangesWithTheContent(): void
    {
        $archive = $this->open(['OEBPS/cover.png' => EpubFixture::PNG]);
        $first = $archive->getCrc('OEBPS/cover.png');
        $archive->close();
        $this->assertSame(crc32(EpubFixture::PNG), $first);

        $archive = $this->open(['OEBPS/cover.png' => EpubFixture::PNG . 'x']);
        $second = $archive->getCrc('oebps/COVER.png');
        $archive->close();
        $this->assertSame(crc32(EpubFixture::PNG . 'x'), $second);
        $this->assertNotSame($first, $second);
    }

    public function testAMissingFileCannotBeOpened(): void
    {
        $this->expectException(EpubReadException::class);

        EpubArchive::open($this->fixture->path('nothing.epub'));
    }

    public function testAFolderCannotBeOpened(): void
    {
        $this->expectException(EpubReadException::class);

        EpubArchive::open($this->fixture->getDir());
    }

    public function testAFileThatIsNotAZipCannotBeOpened(): void
    {
        $this->expectException(EpubReadException::class);
        $this->expectExceptionMessage('not a readable zip archive');

        EpubArchive::open($this->fixture->createFile('fake.epub', str_repeat('not a zip ', 50)));
    }

    public function testAnEmptyFileCannotBeOpened(): void
    {
        // No deprecation or warning either (ZipArchive complains about empty files on some PHP versions)
        $this->expectException(EpubReadException::class);

        EpubArchive::open($this->fixture->createFile('empty.epub', ''));
    }
}
