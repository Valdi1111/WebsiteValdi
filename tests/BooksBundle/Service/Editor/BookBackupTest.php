<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\Editor\BookBackup;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The .bak of a book open in the editor (README §6.17), with the real editor on a temporary library (EditorBook):
 * - the comparison: no .bak yet, the three statuses and the identical files (size and CRC-32), the names paired
 *   with the working copy's lookup (NFC, another letter case) one to one, mimetype left out;
 * - a .bak that cannot be read safely refused as an extraction would refuse it (unsafe names, a file and a folder
 *   with one name, encrypted entries, too many entries, not a zip);
 * - one file of the .bak by the lookup, with the media type of its own package;
 * - the restore through BookEditor::change(): a file written back to its baseline is no change, a file deleted in
 *   the session takes its baseline back from the .epub (not when the .epub changed on disk), META-INF files come
 *   back, everything is checked before anything is changed, and the whole book restored then saved gives the
 *   .bak's files with the .bak's bytes.
 */
class BookBackupTest extends TestCase
{
    use EditorTestHarness;

    private const string OLD_PAGE = 'OEBPS/Text/old.xhtml';

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testWithoutABakTheComparisonSaysSo(): void
    {
        $editor = $this->openBook();

        $this->assertSame(
            ['exists' => false, 'name' => 'Book.epub.bak', 'size' => null, 'modified' => null, 'files' => [], 'identical' => 0],
            $this->backup($editor)->compare($this->book),
        );
    }

    public function testABookNotOpenInTheEditorIsNotFound(): void
    {
        $this->setUpBook(EditorBook::create(...));
        copy($this->epub, $this->bak());
        $backup = $this->backup($this->editor());

        $this->expectException(EditorNotFoundException::class);
        $backup->compare($this->book);
    }

    public function testTheComparisonListsTheFilesThatDiffer(): void
    {
        $editor = $this->openBook();
        $entries = EditorBook::entries();
        $entries[EditorBook::CHAPTER_1] = EditorBook::chapter('Chapter one, as it was');
        unset($entries[EditorBook::EXTRA]);
        $entries[self::OLD_PAGE] = EditorBook::chapter('An old page');
        $this->writeBak($entries);
        touch($this->bak(), 1_700_000_000);

        $comparison = $this->backup($editor)->compare($this->book);

        $this->assertTrue($comparison['exists']);
        $this->assertSame('Book.epub.bak', $comparison['name']);
        $this->assertSame(filesize($this->bak()), $comparison['size']);
        $this->assertSame('2023-11-14T22:13:20+00:00', $comparison['modified']);
        $this->assertSame([
            [
                'path' => EditorBook::CHAPTER_1,
                'backup_path' => EditorBook::CHAPTER_1,
                'status' => BookBackup::STATUS_CHANGED,
                'size' => strlen(EditorBook::chapter('Chapter one')),
                'backup_size' => strlen(EditorBook::chapter('Chapter one, as it was')),
                'text' => true,
            ],
            ['path' => self::OLD_PAGE, 'backup_path' => self::OLD_PAGE, 'status' => BookBackup::STATUS_ONLY_BACKUP, 'size' => null, 'backup_size' => strlen(EditorBook::chapter('An old page')), 'text' => true],
            ['path' => EditorBook::EXTRA, 'backup_path' => null, 'status' => BookBackup::STATUS_ONLY_COPY, 'size' => strlen("not in the manifest\n"), 'backup_size' => null, 'text' => true],
        ], $comparison['files']);
        // container.xml, the package document, chapters 2 and 3, the style sheet, the cover, the font and the nav;
        // never mimetype
        $this->assertSame(8, $comparison['identical']);
    }

    public function testAFileOfTheSameSizeWithOtherBytesIsChanged(): void
    {
        $editor = $this->openBook();
        $entries = EditorBook::entries();
        $entries[EditorBook::STYLE] = "p { margin: 1; }\n";
        $this->writeBak($entries);

        $files = $this->backup($editor)->compare($this->book)['files'];

        $this->assertSame([EditorBook::STYLE], array_column($files, 'path'));
        $this->assertSame($files[0]['size'], $files[0]['backup_size']);
    }

    public function testNamesArePairedWithTheLookupOneToOne(): void
    {
        $editor = $this->openBook();
        $entries = EditorBook::entries();
        // Another letter case, and NFD (u and a combining diaeresis) for a name the working copy has in NFC
        $upper = 'OEBPS/Text/CHAPTER1.xhtml';
        $nfd = \Normalizer::normalize(EditorBook::CHAPTER_3, \Normalizer::FORM_D);
        $this->assertNotSame(EditorBook::CHAPTER_3, $nfd);
        $entries = [$upper => EditorBook::chapter('Upper'), $nfd => EditorBook::chapter('Decomposed')] + $entries;
        unset($entries[EditorBook::CHAPTER_1], $entries[EditorBook::CHAPTER_3]);
        // Both "style.css" and "STYLE.css": the exact name takes the working copy's file, the other one has none
        $entries['OEBPS/Styles/STYLE.css'] = "h1 { }\n";
        $this->writeBak($entries);
        $backup = $this->backup($editor);

        $files = array_column($backup->compare($this->book)['files'], null, 'backup_path');

        $this->assertSame(EditorBook::CHAPTER_1, $files[$upper]['path']);
        $this->assertSame(BookBackup::STATUS_CHANGED, $files[$upper]['status']);
        $this->assertSame(EditorBook::CHAPTER_3, $files[$nfd]['path']);
        $this->assertSame(BookBackup::STATUS_CHANGED, $files[$nfd]['status']);
        $this->assertSame(BookBackup::STATUS_ONLY_BACKUP, $files['OEBPS/Styles/STYLE.css']['status']);
        $this->assertCount(3, $files, 'style.css is identical');

        // The raw file by the same lookup, under its name in the .bak, with the media type of the .bak's package
        $file = $backup->readFile($this->book, 'oebps/text/chapter1.XHTML');
        $this->assertSame($upper, $file['path']);
        $this->assertSame(EditorBook::chapter('Upper'), $file['content']);
        $this->assertSame(sha1(EditorBook::chapter('Upper')), $file['etag']);
        $this->assertSame($nfd, $backup->readFile($this->book, EditorBook::CHAPTER_3)['path']);
        $this->assertSame('image/png', $backup->readFile($this->book, EditorBook::COVER)['media_type']);
        $this->assertSame('font/woff2', $backup->readFile($this->book, EditorBook::FONT)['media_type']);
    }

    public function testAFileTheBakDoesNotHaveIsNotFound(): void
    {
        $editor = $this->openBook();
        $backup = $this->backup($editor);

        $this->assertNotFound(fn () => $backup->readFile($this->book, EditorBook::CHAPTER_1), 'The book has no .bak.');
        copy($this->epub, $this->bak());
        $this->assertNotFound(fn () => $backup->readFile($this->book, 'OEBPS/none.xhtml'), 'The .bak has no file "OEBPS/none.xhtml".');
        $this->assertNotFound(fn () => $backup->readFile($this->book, 'mimetype'), 'The .bak has no file "mimetype".');
        $this->assertNotFound(fn () => $backup->restore($this->book, ['OEBPS/none.xhtml'], false), 'The .bak has no file "OEBPS/none.xhtml".');
    }

    /**
     * @return iterable<string, array{callable(string): void, string}>
     */
    public static function unreadableBaks(): iterable
    {
        yield 'a parent segment' => [static fn (string $bak) => self::zip($bak, ['OEBPS/../../evil.txt' => 'x']), 'unsafe name'];
        yield 'an absolute name' => [static fn (string $bak) => self::zip($bak, ['/etc/evil.txt' => 'x']), 'unsafe name'];
        yield 'a file and a folder' => [static fn (string $bak) => self::zip($bak, ['OEBPS/a' => 'x', 'OEBPS/a/b.txt' => 'y']), 'both as a file and as a folder'];
        yield 'the same name twice' => [static function (string $bak): void {
            // libzip refuses to write a name twice: the second name is changed in the bytes of the zip
            self::zip($bak, ['OEBPS/a.txt' => 'x', 'OEBPS/b.txt' => 'y']);
            file_put_contents($bak, str_replace('OEBPS/b.txt', 'OEBPS/a.txt', (string) file_get_contents($bak)));
        }, 'twice'];
        yield 'an encrypted entry' => [static function (string $bak): void {
            $zip = new \ZipArchive();
            $zip->open($bak, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString('OEBPS/secret.txt', 'secret');
            $zip->setEncryptionName('OEBPS/secret.txt', \ZipArchive::EM_AES_256, 'password');
            $zip->close();
        }, 'encrypted'];
        yield 'too many entries' => [static fn (string $bak) => self::zip($bak, array_fill_keys(array_map(static fn (int $i): string => "f{$i}.txt", range(1, 13)), 'x')), 'at most 12'];
    }

    /**
     * @param callable(string): void $write
     */
    #[DataProvider('unreadableBaks')]
    public function testABakThatCannotBeReadSafelyIsRefused(callable $write, string $reason): void
    {
        $editor = $this->openBook(maxEntries: 12);
        $write($this->bak());
        $backup = $this->backup($editor);

        foreach ([fn () => $backup->compare($this->book), fn () => $backup->readFile($this->book, 'OEBPS/a'), fn () => $backup->restore($this->book, [], true)] as $action) {
            try {
                $action();
                $this->fail('The .bak was read.');
            } catch (EditorException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
        $this->assertSame(EditorBook::chapter('Chapter one'), $this->workingFile(EditorBook::CHAPTER_1));
    }

    public function testABakThatIsNotAZipIsRefused(): void
    {
        $editor = $this->openBook();
        file_put_contents($this->bak(), 'not a zip');

        $this->expectException(EpubReadException::class);
        $this->backup($editor)->compare($this->book);
    }

    public function testRestoringAFileToItsBytesAtTheLastSaveIsNoChange(): void
    {
        $editor = $this->openBook();
        copy($this->epub, $this->bak());
        $editor->writeFile($this->book, EditorBook::CHAPTER_1, EditorBook::chapter('Edited'), sha1(EditorBook::chapter('Chapter one')));
        $this->assertSame(1, $editor->getState($this->book)['modified_count']);

        $answer = $this->backup($editor)->restore($this->book, [EditorBook::CHAPTER_1], false);

        $this->assertSame(['restored' => [EditorBook::CHAPTER_1], 'added' => [], 'deleted' => []], $answer['result']);
        $this->assertSame([['path' => EditorBook::CHAPTER_1, 'etag' => sha1(EditorBook::chapter('Chapter one'))]], $answer['changed']);
        $this->assertSame(EditorBook::chapter('Chapter one'), $this->workingFile(EditorBook::CHAPTER_1));
        $this->assertSame(0, $answer['state']['modified_count']);

        // Restoring it again writes nothing
        $again = $this->backup($editor)->restore($this->book, [EditorBook::CHAPTER_1], false);
        $this->assertSame([], $again['changed']);
        $this->assertSame([], $again['result']['restored']);
    }

    public function testAFileDeletedInTheSessionComesBackAsItWas(): void
    {
        $editor = $this->openBook();
        copy($this->epub, $this->bak());
        $this->operations($editor)->delete($this->book, [EditorBook::EXTRA]);
        $this->assertSame([EditorBook::EXTRA], $this->session->getRemoved());

        $answer = $this->backup($editor)->restore($this->book, [EditorBook::EXTRA], false);

        $this->assertSame(['restored' => [], 'added' => [EditorBook::EXTRA], 'deleted' => []], $answer['result']);
        $this->assertSame([EditorBook::EXTRA], $answer['added']);
        $this->assertSame("not in the manifest\n", $this->workingFile(EditorBook::EXTRA));
        $this->assertSame(0, $answer['state']['modified_count'], 'its baseline from the .epub, its name no longer removed');
        $this->assertSame([], $answer['state']['removed']);
        $this->assertSame([], $this->session->getRemoved());
        $stored = array_column($this->session->getEntries(), null, 'name')[EditorBook::EXTRA];
        $this->assertSame(['name' => EditorBook::EXTRA, 'sha1' => sha1("not in the manifest\n"), 'size' => strlen("not in the manifest\n")], $stored);
        $this->assertFalse($editor->getState($this->book)['dirty'], 'nothing left to save');
    }

    public function testAFileDeletedInTheSessionAndRestoredWithOtherBytesIsOneChangedFile(): void
    {
        $editor = $this->openBook();
        $entries = EditorBook::entries();
        $entries[EditorBook::EXTRA] = "an older note\n";
        $this->writeBak($entries);
        $this->operations($editor)->delete($this->book, [EditorBook::EXTRA]);

        $state = $this->backup($editor)->restore($this->book, [EditorBook::EXTRA], false)['state'];

        $this->assertSame(1, $state['modified_count']);
        $file = self::filesOf($state)[EditorBook::EXTRA];
        $this->assertTrue($file['modified']);
        $this->assertFalse($file['added']);
        $this->assertSame([], $state['removed']);
    }

    public function testAFileDeletedWhileTheEpubChangedOnDiskComesBackAsAnAddedFile(): void
    {
        $editor = $this->openBook();
        copy($this->epub, $this->bak());
        $this->operations($editor)->delete($this->book, [EditorBook::EXTRA]);
        // The .epub is no longer the last save: its files are not the baselines
        $this->fixture->create(EditorBook::opf('Replaced on disk'), EditorBook::entries(), 'library/Series/Book.epub', EditorBook::OPF_PATH);

        $state = $this->backup($editor)->restore($this->book, [EditorBook::EXTRA], false)['state'];

        $this->assertTrue(self::filesOf($state)[EditorBook::EXTRA]['added']);
        $this->assertSame([EditorBook::EXTRA], $state['removed']);
        $this->assertSame(2, $state['modified_count']);
    }

    public function testAFileOfMetaInfComesBack(): void
    {
        $editor = $this->openBook();
        $encryption = '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container"/>';
        $this->writeBak(EditorBook::entries() + ['META-INF/encryption.xml' => $encryption, 'OEBPS/Misc/ch:1.txt' => "colon\n"]);

        $answer = $this->backup($editor)->restore($this->book, ['META-INF/encryption.xml', 'OEBPS/Misc/ch:1.txt'], false);

        $this->assertSame(['META-INF/encryption.xml', 'OEBPS/Misc/ch:1.txt'], $answer['added']);
        $this->assertSame($encryption, $this->workingFile('META-INF/encryption.xml'));
        // Not in the manifest: the Book Browser flags it
        $this->assertFalse(self::filesOf($answer['state'])['OEBPS/Misc/ch:1.txt']['in_manifest']);
        $this->assertSame(2, $answer['state']['modified_count']);
    }

    public function testEverythingIsCheckedBeforeAnythingIsChanged(): void
    {
        $editor = $this->openBook();
        $entries = EditorBook::entries();
        $entries[EditorBook::CHAPTER_1] = EditorBook::chapter('Chapter one, as it was');
        $entries[self::OLD_PAGE] = EditorBook::chapter('An old page');
        $this->writeBak($entries);
        // A stray file where a file of the .bak goes back: the list does not show it, the disk does
        file_put_contents($this->workspace->getContentDir(self::BOOK_ID) . '/' . self::OLD_PAGE, 'stray');
        $backup = $this->backup($editor);
        $this->published = [];

        try {
            $backup->restore($this->book, [], true);
            $this->fail('The restore went on.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('"OEBPS/Text/old.xhtml" is already in the folder of the working copy', $e->getMessage());
        }
        $this->assertSame(EditorBook::chapter('Chapter one'), $this->workingFile(EditorBook::CHAPTER_1), 'written after the checks only');
        $this->assertSame(0, $editor->getState($this->book)['modified_count']);
        $this->assertSame([], $this->published);
    }

    public function testTheLimitsOfAWorkingCopyHold(): void
    {
        $editor = $this->openBook(maxEntries: 11);
        $entries = EditorBook::entries();
        unset($entries[EditorBook::EXTRA]);
        $entries[self::OLD_PAGE] = EditorBook::chapter('An old page');
        $this->writeBak($entries);
        $backup = $this->backup($editor);

        try {
            $backup->restore($this->book, [self::OLD_PAGE], false);
            $this->fail('The restore went on.');
        } catch (EditorException $e) {
            $this->assertSame('A book in the editor has at most 11 files.', $e->getMessage());
        }
        // The whole book deletes notes.txt first: it fits
        $this->assertSame([EditorBook::EXTRA], $backup->restore($this->book, [], true)['result']['deleted']);
    }

    public function testADamagedFileOfTheBakChangesNothing(): void
    {
        $editor = $this->openBook();
        $this->operations($editor)->add($this->book, [['name' => 'OEBPS/Images/new.png', 'content' => EpubFixture::PNG]]);
        $entries = EditorBook::entries();
        $entries[EditorBook::CHAPTER_1] = EditorBook::chapter('Chapter one, as it was');
        $this->writeBak($entries + [self::OLD_PAGE => 'a page whose bytes are damaged on disk'], stored: [self::OLD_PAGE]);
        $raw = (string) file_get_contents($this->bak());
        file_put_contents($this->bak(), str_replace('whose bytes', 'whose BYTES', $raw));
        $backup = $this->backup($editor);

        foreach ([[[self::OLD_PAGE], false], [[], true]] as [$paths, $all]) {
            try {
                $backup->restore($this->book, $paths, $all);
                $this->fail('The restore went on.');
            } catch (EpubReadException $e) {
                $this->assertStringContainsString('"OEBPS/Text/old.xhtml"', $e->getMessage());
            }
        }
        // Read before anything is changed: nothing deleted, nothing written
        $this->assertSame(EpubFixture::PNG, $this->workingFile('OEBPS/Images/new.png'));
        $this->assertSame(EditorBook::chapter('Chapter one'), $this->workingFile(EditorBook::CHAPTER_1));
    }

    public function testFilesRenamedInTheSessionComeBackWithoutARename(): void
    {
        $editor = $this->openBook();
        copy($this->epub, $this->bak());
        $operations = $this->operations($editor);
        // Two chapters swapped: each name holds the other's file, renamed
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_1, 'to' => 'OEBPS/Text/swap.xhtml']]);
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_2, 'to' => EditorBook::CHAPTER_1]]);
        $operations->rename($this->book, [['from' => 'OEBPS/Text/swap.xhtml', 'to' => EditorBook::CHAPTER_2]]);
        // A file deleted, and another one renamed onto its name
        $operations->delete($this->book, [EditorBook::CHAPTER_3]);
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_2, 'to' => EditorBook::CHAPTER_3]]);

        $answer = $this->backup($editor)->restore($this->book, [], true);

        // Written in place they would keep their original names: a Save would move the readers' anchors with them
        $this->assertSame(0, $answer['state']['modified_count'], 'no rename, no change left');
        $this->assertSame([], $answer['state']['removed']);
        foreach ($this->session->getEntries() as $entry) {
            $this->assertArrayNotHasKey('original', $entry, $entry['name']);
        }
        foreach (EditorBook::entries() as $name => $content) {
            $this->assertSame($content, $this->workingFile($name));
        }
        $this->assertFalse($editor->save($this->book, false)['saved'], 'nothing to save');
    }

    public function testARenamedFileRestoredAloneComesBackUnderTheNameOfTheBak(): void
    {
        $editor = $this->openBook();
        copy($this->epub, $this->bak());
        $operations = $this->operations($editor);
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_1, 'to' => 'OEBPS/Text/swap.xhtml']]);
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_2, 'to' => EditorBook::CHAPTER_1]]);

        $answer = $this->backup($editor)->restore($this->book, [EditorBook::CHAPTER_1], false);

        $this->assertSame(['restored' => [], 'added' => [EditorBook::CHAPTER_1], 'deleted' => [EditorBook::CHAPTER_1]], $answer['result']);
        $this->assertSame(EditorBook::chapter('Chapter one'), $this->workingFile(EditorBook::CHAPTER_1));
        $entries = array_column($this->session->getEntries(), null, 'name');
        $this->assertArrayNotHasKey('original', $entries[EditorBook::CHAPTER_1], 'its baseline back: chapter two\'s file is gone, not renamed');
        $this->assertSame(EditorBook::CHAPTER_1, $entries['OEBPS/Text/swap.xhtml']['original'], 'chapter one\'s file is still renamed');
        $this->assertSame([EditorBook::CHAPTER_2], $answer['state']['removed']);
    }

    public function testAFolderOfFilesDeletedFirstCanBecomeAFile(): void
    {
        $editor = $this->openBook();
        $this->operations($editor)->add($this->book, [['name' => 'OEBPS/Misc/a/b.txt', 'content' => "in a folder\n"]]);
        $this->writeBak(EditorBook::entries() + ['OEBPS/Misc/a' => "a file\n"]);

        $answer = $this->backup($editor)->restore($this->book, [], true);

        $this->assertSame(['OEBPS/Misc/a/b.txt'], $answer['result']['deleted']);
        $this->assertSame(['OEBPS/Misc/a'], $answer['result']['added']);
        $this->assertSame("a file\n", $this->workingFile('OEBPS/Misc/a'));

        // A file on disk that is no entry keeps the folder: refused before anything is changed
        $this->operations($editor)->delete($this->book, ['OEBPS/Misc/a']);
        $this->operations($editor)->add($this->book, [['name' => 'OEBPS/Misc/a/b.txt', 'content' => "in a folder\n"]]);
        file_put_contents($this->workspace->getContentDir(self::BOOK_ID) . '/OEBPS/Misc/a/stray.txt', 'stray');
        try {
            $this->backup($editor)->restore($this->book, [], true);
            $this->fail('The restore went on.');
        } catch (EditorException $e) {
            $this->assertSame('"OEBPS/Misc/a" is already in the folder of the working copy.', $e->getMessage());
        }
        $this->assertSame("in a folder\n", $this->workingFile('OEBPS/Misc/a/b.txt'));
    }

    public function testTheWholeBookComesBackOnAnUnsavedSession(): void
    {
        $editor = $this->openBook();
        // A .bak of an earlier session, equal to the .epub
        copy($this->epub, $this->bak());
        $operations = $this->operations($editor);
        $editor->writeFile($this->book, EditorBook::STYLE, "p { margin: 2em; }\n", sha1("p { margin: 0; }\n"));
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_2, 'to' => 'OEBPS/Text/second.xhtml']]);
        $operations->delete($this->book, [EditorBook::EXTRA]);
        $operations->add($this->book, [['name' => 'OEBPS/Images/new.png', 'content' => EpubFixture::PNG]]);
        $this->assertGreaterThan(0, $editor->getState($this->book)['modified_count']);
        $this->published = [];

        $answer = $this->backup($editor)->restore($this->book, [], true);

        $this->assertSame(['OEBPS/Text/second.xhtml', 'OEBPS/Images/new.png'], $answer['result']['deleted']);
        $this->assertEqualsCanonicalizing([EditorBook::CHAPTER_2, EditorBook::EXTRA], $answer['result']['added']);
        $this->assertContains(EditorBook::STYLE, array_column($answer['changed'], 'path'));
        $this->assertContains(EditorBook::OPF_PATH, array_column($answer['changed'], 'path'), 'the references the rename changed');
        $this->assertSame(['OEBPS/Text/second.xhtml', 'OEBPS/Images/new.png'], $answer['deleted'], 'their tabs close');
        $this->assertSame(0, $answer['state']['modified_count'], 'the book as it was: nothing to save');
        $this->assertSame([], $answer['state']['removed']);
        foreach (EditorBook::entries() as $name => $content) {
            $this->assertSame($content, $this->workingFile($name));
        }
        $this->assertSame(EditorBook::opf(), $this->workingFile(EditorBook::OPF_PATH));
        $this->assertSame([], $this->backup($editor)->compare($this->book)['files']);
        $this->assertFalse($editor->save($this->book, false)['saved'], 'nothing to save');
    }

    public function testTheWholeBookRestoredThenSavedHasTheBytesOfTheBak(): void
    {
        $editor = $this->openBook();
        $original = $this->zipEntries();
        $operations = $this->operations($editor);
        $editor->writeFile($this->book, EditorBook::CHAPTER_1, EditorBook::chapter('Edited'), sha1(EditorBook::chapter('Chapter one')));
        $operations->rename($this->book, [['from' => EditorBook::COVER, 'to' => 'OEBPS/Images/front.png']]);
        $operations->delete($this->book, [EditorBook::EXTRA]);
        $operations->add($this->book, [['name' => 'OEBPS/Text/added.xhtml', 'content' => EditorBook::chapter('Added')]]);
        // The first Save keeps the book as it was in the .bak
        $editor->save($this->book, false);
        $this->assertSame($original, self::entriesOf($this->bak()));
        $editor->writeFile($this->book, EditorBook::STYLE, "p { margin: 2em; }\n", sha1("p { margin: 0; }\n"));
        $backup = $this->backup($editor);
        $this->assertSame(
            [EditorBook::OPF_PATH, EditorBook::CHAPTER_1, EditorBook::CHAPTER_2, EditorBook::CHAPTER_3, EditorBook::STYLE, EditorBook::COVER, EditorBook::EXTRA, 'OEBPS/Images/front.png', 'OEBPS/Text/added.xhtml'],
            array_column($backup->compare($this->book)['files'], 'path'),
        );

        $answer = $backup->restore($this->book, [], true);
        $this->assertGreaterThan(0, $answer['state']['modified_count']);
        $this->assertSame([], $backup->compare($this->book)['files']);
        $this->assertTrue($editor->save($this->book, false)['saved']);

        $saved = $this->zipEntries();
        $this->assertSame('mimetype', array_key_first($saved));
        ksort($saved);
        ksort($original);
        $this->assertSame($original, $saved, 'the .bak\'s files with the .bak\'s bytes');
        $bak = self::entriesOf($this->bak());
        ksort($bak);
        $this->assertSame($original, $bak, 'later Saves of the session keep the .bak');
    }

    /**
     * The book (EditorBook) open in the editor, on a workspace that takes at most $maxEntries entries.
     */
    private function openBook(int $maxEntries = EpubWorkspace::MAX_ENTRIES): BookEditor
    {
        $this->setUpBook(EditorBook::create(...));
        $this->workspace = new EpubWorkspace($this->fixture->path('share'), null, $maxEntries);
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        return $editor;
    }

    private function backup(BookEditor $editor): BookBackup
    {
        $sessions = $this->createStub(BookEditSessionRepository::class);
        $sessions->method('findForBook')->willReturnCallback(fn (): ?BookEditSession => $this->session);

        return new BookBackup($editor, new BookFileLocator(), $this->workspace, new EpubPackageReader(), $sessions);
    }

    private function bak(): string
    {
        return $this->epub . BookBackup::SUFFIX;
    }

    /**
     * Writes the .bak: the book with these entries after mimetype, container.xml and the package document.
     *
     * @param array<string, string> $entries
     * @param list<string>          $stored  entries stored rather than deflated (their bytes can be found in the file)
     */
    private function writeBak(array $entries, array $stored = []): void
    {
        $this->fixture->create(EditorBook::opf(), $entries, 'library/Series/Book.epub.bak', EditorBook::OPF_PATH);
        if ($stored !== []) {
            $zip = new \ZipArchive();
            $zip->open($this->bak());
            foreach ($stored as $name) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
            $zip->close();
        }
    }

    /**
     * A zip with these entries only.
     *
     * @param array<string, string> $entries
     */
    private static function zip(string $path, array $entries): void
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString((string) $name, $content);
        }
        $zip->close();
    }

    /**
     * The entries of a zip, in zip order, with their content.
     *
     * @return array<string, string>
     */
    private static function entriesOf(string $path): array
    {
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::RDONLY);
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entries[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
        }
        $zip->close();

        return $entries;
    }

    private function assertNotFound(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('No EditorNotFoundException.');
        } catch (EditorNotFoundException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
