<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The working copies of the editor: extraction keeps every entry with its zip order, size and sha1, refuses what
 * could not be extracted safely (unsafe names, a file and a folder with one name, encrypted entries, too many or too
 * large entries) without leaving a half copy, and the working copy only reads and writes the entries it lists.
 */
class EpubWorkspaceTest extends TestCase
{
    private EpubFixture $fixture;
    private string $root;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->root = $this->fixture->path('share/books-editor');
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testExtractionKeepsEveryEntryInZipOrderWithItsSizeAndSha1(): void
    {
        $epub = EditorBook::create($this->fixture);
        $workspace = new EpubWorkspace($this->root);

        $copy = $workspace->extract($epub, 7);

        $this->assertSame($this->root . '/7/content', $copy->getDir());
        $this->assertTrue($workspace->exists(7));
        $names = array_column($copy->getEntries(), 'name');
        $this->assertSame(['mimetype', 'META-INF/container.xml', EditorBook::OPF_PATH, ...array_keys(EditorBook::entries())], $names);
        foreach (EditorBook::entries() as $name => $content) {
            $this->assertSame($content, file_get_contents($copy->pathOf($name)), $name);
        }
        $cover = $copy->getEntries()[array_search(EditorBook::COVER, $names, true)];
        $this->assertSame(['name' => EditorBook::COVER, 'sha1' => sha1(EpubFixture::PNG), 'size' => strlen(EpubFixture::PNG)], $cover);
        $this->assertSame([], $copy->getModifiedNames());
        $this->assertDirectoryDoesNotExist($this->root . '/7/content.extracting');
    }

    public function testAnotherExtractionReplacesTheOldCopy(): void
    {
        $workspace = new EpubWorkspace($this->root);
        $copy = $workspace->extract(EditorBook::create($this->fixture), 7);
        file_put_contents($copy->getDir() . '/leftover.txt', 'old');

        $workspace->extract(EditorBook::create($this->fixture), 7);

        $this->assertFileDoesNotExist($this->root . '/7/content/leftover.txt');
    }

    public function testRemoveDeletesTheFolderOfTheBook(): void
    {
        $workspace = new EpubWorkspace($this->root);
        $workspace->extract(EditorBook::create($this->fixture), 7);

        $workspace->remove(7);
        $workspace->remove(8);

        $this->assertFalse($workspace->exists(7));
        $this->assertDirectoryDoesNotExist($this->root . '/7');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeNames(): iterable
    {
        yield 'parent segment' => ['OEBPS/../../evil.txt'];
        yield 'absolute' => ['/etc/evil.txt'];
        yield 'backslash' => ['OEBPS\\evil.txt'];
        yield 'empty segment' => ['OEBPS//evil.txt'];
        yield 'dot segment' => ['OEBPS/./evil.txt'];
        yield 'drive letter' => ['C:/evil.txt'];
    }

    #[DataProvider('unsafeNames')]
    public function testAnUnsafeEntryNameIsRefusedAndNothingIsLeft(string $name): void
    {
        $epub = $this->fixture->create(EditorBook::opf(), [$name => 'evil'], 'library/Evil.epub', EditorBook::OPF_PATH);
        $workspace = new EpubWorkspace($this->root);

        try {
            $workspace->extract($epub, 9);
            $this->fail('The unsafe name was accepted.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('name', $e->getMessage());
        }

        $this->assertFalse($workspace->exists(9));
        $this->assertDirectoryDoesNotExist($this->root . '/9/content.extracting');
        $this->assertFileDoesNotExist($this->fixture->path('evil.txt'));
    }

    public function testNulInANameIsRefused(): void
    {
        $this->expectException(EditorException::class);

        EpubWorkspace::checkEntryName("OEBPS/a\0b.txt");
    }

    public function testANameThatIsNotUtf8IsRefused(): void
    {
        $this->expectException(EditorException::class);

        EpubWorkspace::checkEntryName("OEBPS/\xff\xfe.txt");
    }

    public function testLibzipGivesANameWithoutTheUtf8FlagAsUtf8(): void
    {
        // Not UTF-8 and without the zip's UTF-8 flag: libzip reads it as CP437, so the working copy gets a UTF-8 name
        $epub = $this->fixture->create(EditorBook::opf(), ["OEBPS/\x81ber.txt" => 'cp437'], 'library/Cp437.epub', EditorBook::OPF_PATH);

        $copy = (new EpubWorkspace($this->root))->extract($epub, 9);

        $this->assertContains('OEBPS/über.txt', array_column($copy->getEntries(), 'name'));
    }

    public function testDirectoryEntriesAreSkippedButChecked(): void
    {
        $this->assertNull(EpubWorkspace::checkEntryName('OEBPS/Images/'));

        $this->expectException(EditorException::class);
        EpubWorkspace::checkEntryName('../outside/');
    }

    public function testAFileAndAFolderWithTheSameNameAreRefused(): void
    {
        $epub = $this->fixture->create(EditorBook::opf(), ['OEBPS/Text' => 'a file', 'OEBPS/Text/chapter.xhtml' => 'a chapter'], 'library/Clash.epub', EditorBook::OPF_PATH);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('both as a file and as a folder');

        (new EpubWorkspace($this->root))->extract($epub, 9);
    }

    public function testAnEncryptedZipEntryIsRefused(): void
    {
        $epub = $this->fixture->create(EditorBook::opf(), ['OEBPS/secret.txt' => 'secret'], 'library/Secret.epub', EditorBook::OPF_PATH);
        $zip = new \ZipArchive();
        $zip->open($epub);
        $zip->setEncryptionName('OEBPS/secret.txt', \ZipArchive::EM_AES_256, 'password');
        $zip->close();

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('encrypted');

        (new EpubWorkspace($this->root))->extract($epub, 9);
    }

    public function testTooManyEntriesAreRefused(): void
    {
        $epub = EditorBook::create($this->fixture);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('entries');

        (new EpubWorkspace($this->root, maxEntries: 5))->extract($epub, 9);
    }

    public function testABookTooLargeOnceExtractedIsRefused(): void
    {
        $epub = $this->fixture->create(EditorBook::opf(), ['OEBPS/big.txt' => str_repeat('a', 4096)], 'library/Big.epub', EditorBook::OPF_PATH);
        $workspace = new EpubWorkspace($this->root, maxTotalBytes: 2048);

        try {
            $workspace->extract($epub, 9);
            $this->fail('The large book was accepted.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('larger than', $e->getMessage());
        }
        $this->assertFalse($workspace->exists(9));
    }

    public function testAFileThatIsNotAZipIsRefused(): void
    {
        $path = $this->fixture->createFile('library/Broken.epub', 'not a zip');

        $this->expectException(EpubReadException::class);

        (new EpubWorkspace($this->root))->extract($path, 9);
    }

    public function testTheFingerprintChangesWithTheContent(): void
    {
        $path = $this->fixture->createFile('library/a.epub', 'one');
        $before = EpubWorkspace::fingerprint($path);
        file_put_contents($path, 'two');

        $after = EpubWorkspace::fingerprint($path);

        $this->assertSame(['size' => 3, 'mtime' => $before['mtime'], 'sha1' => sha1('one')], $before);
        $this->assertSame(sha1('two'), $after['sha1']);
        $this->assertNotEquals($before, $after);
    }

    public function testTheWorkingCopyResolvesNamesExactlyThenInNfcThenInAnotherCase(): void
    {
        $copy = (new EpubWorkspace($this->root))->extract(EditorBook::create($this->fixture), 7);

        $this->assertSame(EditorBook::STYLE, $copy->resolve(EditorBook::STYLE));
        // "ü" decomposed (u + combining diaeresis), as a macOS file name would be
        $this->assertSame(EditorBook::CHAPTER_3, $copy->resolve("OEBPS/Text/Chapter u\u{0308} 3.xhtml"));
        $this->assertSame(EditorBook::STYLE, $copy->resolve('oebps/styles/STYLE.css'));
        $this->assertNull($copy->resolve('OEBPS/Styles/missing.css'));
        $this->assertNull($copy->resolve('../../etc/passwd'));
        $this->assertTrue($copy->has(EditorBook::COVER));
    }

    public function testTheWorkingCopyNeverBuildsAPathFromAnUnknownName(): void
    {
        $copy = (new EpubWorkspace($this->root))->extract(EditorBook::create($this->fixture), 7);

        $this->expectException(EditorNotFoundException::class);

        $copy->pathOf('../../../etc/passwd');
    }

    public function testWritesAreReportedAsModifiedAndASnapshotHasTheCurrentHashes(): void
    {
        $copy = (new EpubWorkspace($this->root))->extract(EditorBook::create($this->fixture), 7);

        $copy->write(EditorBook::STYLE, "p { margin: 1em; }\n");

        $this->assertSame([EditorBook::STYLE], $copy->getModifiedNames());
        $this->assertSame(sha1("p { margin: 1em; }\n"), $copy->currentSha1(EditorBook::STYLE));
        $this->assertSame(sha1("p { margin: 0; }\n"), $copy->getOriginalSha1(EditorBook::STYLE));
        $snapshot = $copy->snapshot();
        $this->assertSame(array_column($copy->getEntries(), 'name'), array_column($snapshot, 'name'));
        $this->assertSame(sha1("p { margin: 1em; }\n"), $snapshot[array_search(EditorBook::STYLE, array_column($snapshot, 'name'), true)]['sha1']);
        // No temporary file left next to it
        $this->assertSame(['style.css'], array_values(array_diff(scandir(dirname($copy->pathOf(EditorBook::STYLE))), ['.', '..'])));
    }

    public function testAMissingFileIsModifiedAndStopsASnapshot(): void
    {
        $copy = (new EpubWorkspace($this->root))->extract(EditorBook::create($this->fixture), 7);
        unlink($copy->pathOf(EditorBook::EXTRA));

        $this->assertSame([EditorBook::EXTRA], $copy->getModifiedNames());
        $this->expectException(EpubReadException::class);
        $copy->snapshot();
    }

    public function testReadingAnEntryLargerThanTheCapIsRefused(): void
    {
        $copy = (new EpubWorkspace($this->root))->extract(EditorBook::create($this->fixture), 7);

        $this->assertSame("p { margin: 0; }\n", $copy->read(EditorBook::STYLE));
        $this->assertNull($copy->read('OEBPS/missing.css'));
        $this->expectException(EpubReadException::class);
        $copy->read(EditorBook::FONT, 10);
    }
}
