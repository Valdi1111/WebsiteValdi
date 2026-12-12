<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * The file operations (README §6.10) on an EPUB 2 book (FileOperationsBook) and an EPUB 3 one (EditorBook), with
 * the real editor on a temporary library:
 * - rename and move: every reference changed href by href, fragments kept, URL-encoded and XML-escaped names, CSS
 *   url() and @import, srcset, the moved file's own links, every other byte as it was (byte order mark, mixed line
 *   breaks, &nbsp;); refused while a file to change is not well-formed;
 * - delete: manifest, spine, guide, landmarks, cover marks, encryption.xml; the references left listed first;
 * - add, new XHTML file, spine order and linear, cover, on both versions;
 * - the session's list through Save (the zip's entries and order, mimetype first), Discard, Close, and the readers'
 *   anchors following the renamed files at Save only.
 */
class BookFileOperationsTest extends TestCase
{
    use EditorTestHarness;

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testRenamingAnImageIntoAnotherFolderChangesEveryReferenceToIt(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $answer = $this->operations($editor)->rename($this->book, [['from' => FileOperationsBook::COVER, 'to' => 'OEBPS/Pictures/front.jpg']]);

        $this->assertSame([['from' => FileOperationsBook::COVER, 'to' => 'OEBPS/Pictures/front.jpg']], $answer['result']['renamed']);
        $this->assertSame([['from' => FileOperationsBook::COVER, 'to' => 'OEBPS/Pictures/front.jpg']], $answer['renamed']);
        $this->assertEqualsCanonicalizing([
            ['path' => FileOperationsBook::OPF_PATH, 'references' => 1],
            ['path' => FileOperationsBook::COVER_PAGE, 'references' => 1],
            ['path' => FileOperationsBook::CHAPTER_1, 'references' => 1],
            ['path' => FileOperationsBook::CHAPTER_U, 'references' => 1],
            ['path' => FileOperationsBook::STYLE, 'references' => 1],
        ], $answer['result']['files']);
        $this->assertEqualsCanonicalizing(array_column($answer['result']['files'], 'path'), array_column($answer['changed'], 'path'));
        $this->assertSame(str_replace('href="Images/cover.jpg"', 'href="Pictures/front.jpg"', FileOperationsBook::opf()), $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertSame(str_replace('../Images/cover.jpg', '../Pictures/front.jpg', FileOperationsBook::coverPage()), $this->workingFile(FileOperationsBook::COVER_PAGE));
        $this->assertSame(str_replace('../Images/cover.jpg 2x', '../Pictures/front.jpg 2x', FileOperationsBook::chapter1()), $this->workingFile(FileOperationsBook::CHAPTER_1), 'byte for byte: BOM, line breaks, &nbsp;');
        $this->assertSame(str_replace('url(../Images/cover.jpg)', 'url(../Pictures/front.jpg)', FileOperationsBook::chapterU()), $this->workingFile(FileOperationsBook::CHAPTER_U));
        $this->assertSame(str_replace("url('../Images/cover.jpg')", "url('../Pictures/front.jpg')", FileOperationsBook::style()), $this->workingFile(FileOperationsBook::STYLE), 'the comment stays');
        $this->assertSame(EpubFixture::JPEG, $this->workingFile('OEBPS/Pictures/front.jpg'));
        $files = self::filesOf($answer['state']);
        $this->assertSame(FileOperationsBook::COVER, $files['OEBPS/Pictures/front.jpg']['original']);
        $this->assertSame('cover', $files['OEBPS/Pictures/front.jpg']['manifest_id']);
        $this->assertTrue($answer['state']['dirty']);
        $this->assertSame(6, $answer['state']['modified_count'], 'the image and the five files changed');
        $stored = array_column($this->session->getEntries(), null, 'name')['OEBPS/Pictures/front.jpg'];
        $this->assertSame(FileOperationsBook::COVER, $stored['original'], 'the session stores the new list');
        $this->assertSame(['recreate'], $this->published);
    }

    public function testMovingAPageChangesItsOwnLinksAndTheLinksToIt(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $answer = $this->operations($editor)->rename($this->book, [['from' => FileOperationsBook::CHAPTER_1, 'to' => 'OEBPS/chapter1.xhtml']]);

        $expected = strtr(FileOperationsBook::chapter1(), [
            'href="../Styles/style.css"' => 'href="Styles/style.css"',
            'href="Chapter%20%C3%BC.xhtml#n1"' => 'href="Text/Chapter%20%C3%BC.xhtml#n1"',
            "href='Chapter%20%C3%BC.xhtml'" => "href='Text/Chapter%20%C3%BC.xhtml'",
            'src="../Images/a&amp;b%20(1).png"' => 'src="Images/a&amp;b%20(1).png"',
            'srcset="../Images/a&amp;b%20(1).png 1x, ../Images/cover.jpg 2x"' => 'srcset="Images/a&amp;b%20(1).png 1x, Images/cover.jpg 2x"',
        ]);
        $this->assertSame($expected, $this->workingFile('OEBPS/chapter1.xhtml'), 'the fragment-only and the external links stay');
        $this->assertStringContainsString('href="chapter1.xhtml"', $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertStringContainsString('href="chapter1.xhtml#start"', $this->workingFile(FileOperationsBook::OPF_PATH), 'the guide, fragment kept');
        $this->assertStringContainsString('<content src="chapter1.xhtml#start"/>', $this->workingFile(FileOperationsBook::NCX));
        $this->assertStringContainsString('<a href="../chapter1.xhtml#start">', $this->workingFile(FileOperationsBook::CHAPTER_U));
        $this->assertEqualsCanonicalizing(['OEBPS/chapter1.xhtml', FileOperationsBook::OPF_PATH, FileOperationsBook::NCX, FileOperationsBook::CHAPTER_U], array_column($answer['changed'], 'path'));
        $this->assertSame(sha1($expected), array_column($answer['changed'], 'etag', 'path')['OEBPS/chapter1.xhtml'], 'the tab of the moved page reloads under its new name');
        // The spine and the reading order are the same
        $this->assertSame(FileOperationsBook::COVER_PAGE, $answer['state']['files'][0]['path']);
        $this->assertSame('OEBPS/chapter1.xhtml', $answer['state']['files'][1]['path']);
    }

    public function testANameWithAmpersandQuoteAndParenthesesIsEscapedForEachPlace(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->operations($editor)->rename($this->book, [['from' => FileOperationsBook::PICTURE, 'to' => "OEBPS/Images/Tom & Jerry's (2).png"]]);

        // A double-quoted attribute: & escaped, ' as it is
        $this->assertStringContainsString('<item id="pic" href="Images/Tom%20&amp;%20Jerry\'s%20(2).png" media-type="image/png"/>', $this->workingFile(FileOperationsBook::OPF_PATH));
        $chapter1 = $this->workingFile(FileOperationsBook::CHAPTER_1);
        $this->assertStringContainsString('src="../Images/Tom%20&amp;%20Jerry\'s%20(2).png"', $chapter1);
        $this->assertStringContainsString('srcset="../Images/Tom%20&amp;%20Jerry\'s%20(2).png 1x, ../Images/cover.jpg 2x"', $chapter1);
        // A single-quoted url() in a double-quoted style attribute: the quote percent-encoded, & escaped for XML
        $this->assertStringContainsString("style=\"background: url('../Images/Tom%20&amp;%20Jerry%27s%20(2).png')\"", $this->workingFile(FileOperationsBook::CHAPTER_U));
        // A double-quoted url() of a CSS file: no XML escape
        $this->assertStringContainsString("url(\"../Images/Tom%20&%20Jerry's%20(2).png\")", $this->workingFile(FileOperationsBook::STYLE));
        $this->assertTrue((new XmlWellFormednessChecker())->check($this->workingFile(FileOperationsBook::OPF_PATH))['well_formed']);
    }

    public function testAnUnquotedCssUrlAndAnImportFollowTheirFiles(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $operations->rename($this->book, [['from' => FileOperationsBook::FONT, 'to' => 'OEBPS/Fonts/my serif (1).ttf']]);
        $operations->rename($this->book, [['from' => FileOperationsBook::FONTS_STYLE, 'to' => 'OEBPS/Styles/base/fonts.css']]);

        $this->assertSame("@font-face { font-family: Serif; src: url(../../Fonts/my%20serif%20%281%29.ttf); }\n", $this->workingFile('OEBPS/Styles/base/fonts.css'), 'unquoted: parentheses encoded, and the moved file\'s own link');
        $this->assertStringStartsWith("@import 'base/fonts.css';\n", $this->workingFile(FileOperationsBook::STYLE));
    }

    public function testAStyleSheetProcessingInstructionAndCssEscapesFollowARename(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        // A "/*" in a string starts no comment; "\." and "\ \(1\)" are CSS escapes of the names
        $style = "p::before { content: \"/*\" }\nbody { background: url(../Images/cover\\.jpg) }\nh1 { background: url(../Images/a&b\\ \\(1\\).png) }\n/* end */\n";
        $editor->writeFile($this->book, FileOperationsBook::STYLE, $style, sha1(FileOperationsBook::style()));
        $page = str_replace("?>\n", "?>\n<?xml-stylesheet type=\"text/css\" href=\"../Styles/style.css\"?>\n", FileOperationsBook::coverPage());
        $editor->writeFile($this->book, FileOperationsBook::COVER_PAGE, $page, sha1(FileOperationsBook::coverPage()));

        $this->operations($editor)->rename($this->book, [
            ['from' => FileOperationsBook::COVER, 'to' => 'OEBPS/Images/front.jpg'],
            ['from' => FileOperationsBook::STYLE, 'to' => 'OEBPS/main.css'],
        ]);

        $this->assertSame("p::before { content: \"/*\" }\nbody { background: url(Images/front.jpg) }\nh1 { background: url(Images/a&b%20%281%29.png) }\n/* end */\n", $this->workingFile('OEBPS/main.css'));
        $this->assertSame(str_replace(['href="../Styles/style.css"', '../Images/cover.jpg'], ['href="../main.css"', '../Images/front.jpg'], $page), $this->workingFile(FileOperationsBook::COVER_PAGE));
    }

    public function testTheRenamePreviewTellsWhatChangesAndWritesNothing(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        // The name as a macOS href would give it (decomposed "ü")
        $preview = $this->operations($editor)->renamePreview($this->book, [['from' => "OEBPS/Text/Chapter u\u{0308}.xhtml", 'to' => 'OEBPS/Text/chapter2.xhtml']]);

        $this->assertSame([['from' => FileOperationsBook::CHAPTER_U, 'to' => 'OEBPS/Text/chapter2.xhtml']], $preview['renames'], 'the entry it designates');
        $this->assertEqualsCanonicalizing([
            ['path' => FileOperationsBook::OPF_PATH, 'references' => 1],
            ['path' => FileOperationsBook::NCX, 'references' => 1],
            ['path' => FileOperationsBook::CHAPTER_1, 'references' => 2],
        ], $preview['files']);
        $this->assertSame([], $preview['not_well_formed']);
        $this->assertArrayNotHasKey('edits', $preview);
        $this->assertSame(FileOperationsBook::opf(), $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertFalse($this->session->isDirty());
    }

    public function testARenameIsRefusedWhileAFileToChangeIsNotWellFormed(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $broken = str_replace('<h1 id="n1">Due</h1>', '<h1 id="n1">Due', FileOperationsBook::chapterU());
        $editor->writeFile($this->book, FileOperationsBook::CHAPTER_U, $broken, sha1(FileOperationsBook::chapterU()));
        $operations = $this->operations($editor);

        $preview = $operations->renamePreview($this->book, [['from' => FileOperationsBook::CHAPTER_1, 'to' => 'OEBPS/Text/one.xhtml']]);
        $this->assertSame([FileOperationsBook::CHAPTER_U], array_column($preview['not_well_formed'], 'path'));

        try {
            $operations->rename($this->book, [['from' => FileOperationsBook::CHAPTER_1, 'to' => 'OEBPS/Text/one.xhtml']]);
            $this->fail('A file that is not well-formed was changed.');
        } catch (EditorFilesNotWellFormedException $e) {
            $this->assertSame(FileOperationsBook::CHAPTER_U, $e->getFiles()[0]['path']);
            $this->assertStringContainsString('not well-formed', $e->getMessage());
        }
        $this->assertSame(FileOperationsBook::chapter1(), $this->workingFile(FileOperationsBook::CHAPTER_1));
        $this->assertSame(FileOperationsBook::opf(), $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertNotNull($this->session->getEntries()[0]);
        $this->assertSame([], array_filter(array_column($this->session->getEntries(), 'original')));

        // A file that does not refer to the renamed one does not stop it (CSS is not checked)
        $operations->rename($this->book, [['from' => FileOperationsBook::FONT, 'to' => 'OEBPS/Fonts/other.ttf']]);
        $this->assertStringContainsString('url(../Fonts/other.ttf)', $this->workingFile(FileOperationsBook::FONTS_STYLE));
    }

    public function testABrokenTagThatHidesAReferenceStopsTheRename(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        // An unquoted href: the patterns see no reference, the file still names chapter1.xhtml
        $broken = str_replace('<a href="chapter1.xhtml#start">', '<a href=chapter1.xhtml#start>', FileOperationsBook::chapterU());
        $editor->writeFile($this->book, FileOperationsBook::CHAPTER_U, $broken, sha1(FileOperationsBook::chapterU()));
        $operations = $this->operations($editor);

        $preview = $operations->renamePreview($this->book, [['from' => FileOperationsBook::CHAPTER_1, 'to' => 'OEBPS/Text/one.xhtml']]);

        $this->assertSame([FileOperationsBook::CHAPTER_U], array_column($preview['not_well_formed'], 'path'));
        $this->assertNotContains(FileOperationsBook::CHAPTER_U, array_column($preview['files'], 'path'), 'no reference found in it');
        $this->expectException(EditorFilesNotWellFormedException::class);
        $operations->rename($this->book, [['from' => FileOperationsBook::CHAPTER_1, 'to' => 'OEBPS/Text/one.xhtml']]);
    }

    public function testANameWithAColonIsFoundInAFileThatIsNotWellFormed(): void
    {
        // A file of the zip may have a ":" in its name (a new name may not). relativeHref() writes it "./ch:%201.xhtml"
        // from its own folder; the NCX names it from another one, unquoted: the patterns see no reference there
        $colon = 'OEBPS/Text/ch: 1.xhtml';
        $this->setUpBook(static fn (EpubFixture $fixture): string => $fixture->create(FileOperationsBook::opf(), FileOperationsBook::entries() + [$colon => FileOperationsBook::chapter1()], 'library/Series/Book.epub', FileOperationsBook::OPF_PATH));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $broken = str_replace('<content src="Text/chapter1.xhtml#start"/>', '<content src=Text/ch:%201.xhtml />', FileOperationsBook::ncx());
        $editor->writeFile($this->book, FileOperationsBook::NCX, $broken, sha1(FileOperationsBook::ncx()));

        $preview = $this->operations($editor)->renamePreview($this->book, [['from' => $colon, 'to' => 'OEBPS/Text/ch1.xhtml']]);

        $this->assertSame([FileOperationsBook::NCX], array_column($preview['not_well_formed'], 'path'));
    }

    public function testAPageThatMovesMustBeWellFormed(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $broken = str_replace('<a href="chapter1.xhtml#start">', '<a href=chapter1.xhtml#start>', FileOperationsBook::chapterU());
        $editor->writeFile($this->book, FileOperationsBook::CHAPTER_U, $broken, sha1(FileOperationsBook::chapterU()));

        $preview = $this->operations($editor)->renamePreview($this->book, [['from' => FileOperationsBook::CHAPTER_U, 'to' => 'OEBPS/chapter2.xhtml']]);

        $this->assertSame([FileOperationsBook::CHAPTER_U], array_column($preview['not_well_formed'], 'path'), 'its own links may be hidden');
    }

    public function testRenamesThatCannotBeMadeAreRefusedBeforeAnythingChanges(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $refused = [
            'the package document' => [[FileOperationsBook::OPF_PATH, 'OEBPS/package.opf'], 'name is fixed'],
            'container.xml' => [['META-INF/container.xml', 'META-INF/other.xml'], 'name is fixed'],
            'mimetype' => [['mimetype', 'other'], 'name is fixed'],
            'another extension' => [[FileOperationsBook::COVER, 'OEBPS/Images/cover.png'], 'keeps the extension'],
            'an existing name' => [[FileOperationsBook::COVER, FileOperationsBook::PICTURE], 'already has'],
            'an unsafe name' => [[FileOperationsBook::COVER, '../cover.jpg'], 'not a valid path'],
            'into META-INF' => [[FileOperationsBook::COVER, 'META-INF/cover.jpg'], 'container'],
            'the same name' => [[FileOperationsBook::COVER, FileOperationsBook::COVER], 'Nothing to rename'],
        ];
        foreach ($refused as $case => [[$from, $to], $reason]) {
            try {
                $operations->rename($this->book, [['from' => $from, 'to' => $to]]);
                $this->fail(sprintf('Renaming %s was accepted.', $case));
            } catch (EditorException $e) {
                $this->assertStringContainsString($reason, $e->getMessage(), $case);
            }
        }
        try {
            $operations->rename($this->book, [['from' => FileOperationsBook::COVER, 'to' => 'OEBPS/a.jpg'], ['from' => 'OEBPS/Images/A&B (1).png', 'to' => 'OEBPS/A.JPG']]);
            $this->fail('Two files got one name.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('keeps the extension', $e->getMessage());
        }
        try {
            $operations->rename($this->book, [['from' => FileOperationsBook::COVER, 'to' => 'OEBPS/a.jpg'], ['from' => FileOperationsBook::STYLE, 'to' => 'OEBPS/a.jpg/style.css']]);
            $this->fail('A file and a folder got one name.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('both a file and a folder', $e->getMessage());
        }
        $this->expectException(EditorNotFoundException::class);
        $operations->rename($this->book, [['from' => 'OEBPS/none.jpg', 'to' => 'OEBPS/a.jpg']]);
    }

    public function testARenameThatWouldFailOnDiskIsRefusedBeforeAnyReferenceIsWritten(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);
        $operations->add($this->book, [['name' => 'OEBPS/d.xhtml/c.xhtml', 'content' => EditorBook::chapter('C')]]);
        $opf = $this->workingFile(FileOperationsBook::OPF_PATH);
        $dir = $this->workspace->getContentDir(self::BOOK_ID);
        // What the list does not show: a folder left in the working copy's folder
        mkdir($dir . '/OEBPS/Text/stray.xhtml');

        foreach ([
            'its own name as a folder' => [FileOperationsBook::CHAPTER_1, FileOperationsBook::CHAPTER_1 . '/x.xhtml', 'both a file and a folder'],
            'the name of its own folder' => ['OEBPS/d.xhtml/c.xhtml', 'OEBPS/d.xhtml', 'both a file and a folder'],
            'a name taken on disk' => [FileOperationsBook::CHAPTER_1, 'OEBPS/Text/stray.xhtml', 'already in the folder of the working copy'],
        ] as $case => [$from, $to, $reason]) {
            foreach (['renamePreview', 'rename'] as $method) {
                try {
                    $operations->{$method}($this->book, [['from' => $from, 'to' => $to]]);
                    $this->fail(sprintf('%s: %s was accepted.', $method, $case));
                } catch (EditorException $e) {
                    $this->assertStringContainsString($reason, $e->getMessage(), $case);
                }
            }
        }
        $this->assertSame($opf, $this->workingFile(FileOperationsBook::OPF_PATH), 'no reference written');
        $this->assertSame(FileOperationsBook::ncx(), $this->workingFile(FileOperationsBook::NCX));
        $this->assertSame(FileOperationsBook::chapterU(), $this->workingFile(FileOperationsBook::CHAPTER_U));
        $this->assertSame([], $this->workspace->open(self::BOOK_ID, $this->session->getEntries())->getRenames());
    }

    public function testARenameInAnotherLetterCaseOfItsOwnName(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->operations($editor)->rename($this->book, [['from' => FileOperationsBook::CHAPTER_1, 'to' => 'OEBPS/Text/Chapter1.xhtml']]);

        $this->assertStringContainsString('href="Text/Chapter1.xhtml"', $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertSame([FileOperationsBook::CHAPTER_1 => 'OEBPS/Text/Chapter1.xhtml'], $this->workspace->open(self::BOOK_ID, $this->session->getEntries())->getRenames());
    }

    public function testTheObfuscatedFontKeepsItsEncryptionEntryWhenRenamedAndLosesItWhenDeleted(): void
    {
        $encryption = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<encryption xmlns="urn:oasis:names:tc:opendocument:xmlns:container" xmlns:enc="http://www.w3.org/2001/04/xmlenc#">'
            . '<enc:EncryptedData><enc:EncryptionMethod Algorithm="http://www.idpf.org/2008/embedding"/>'
            . '<enc:CipherData><enc:CipherReference URI="OEBPS/Fonts/serif.ttf"/></enc:CipherData></enc:EncryptedData></encryption>' . "\n";
        $this->setUpBook(fn (EpubFixture $fixture): string => $fixture->create(FileOperationsBook::opf(), FileOperationsBook::entries() + [EpubEncryption::PATH => $encryption], 'library/Series/Book.epub', FileOperationsBook::OPF_PATH));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $answer = $operations->rename($this->book, [['from' => FileOperationsBook::FONT, 'to' => 'OEBPS/Fonts/Serif Book.ttf']]);

        $this->assertStringContainsString('URI="OEBPS/Fonts/Serif%20Book.ttf"', $this->workingFile(EpubEncryption::PATH), 'relative to the root of the book');
        $this->assertTrue(self::filesOf($answer['state'])['OEBPS/Fonts/Serif Book.ttf']['obfuscated']);

        $preview = $operations->deletePreview($this->book, ['OEBPS/Fonts/Serif Book.ttf']);
        $this->assertSame([FileOperationsBook::FONTS_STYLE], array_column($preview['references'], 'path'), 'not encryption.xml, whose entry goes with the font');

        $answer = $operations->delete($this->book, ['OEBPS/Fonts/Serif Book.ttf']);

        $this->assertFileDoesNotExist($this->workspace->getContentDir(self::BOOK_ID) . '/' . EpubEncryption::PATH, 'nothing obfuscated any more');
        $this->assertSame(['OEBPS/Fonts/Serif Book.ttf', EpubEncryption::PATH], $answer['deleted']);
        $this->assertSame([EpubEncryption::PATH, FileOperationsBook::FONT], $this->sortedList($this->session->getRemoved()));
    }

    public function testDeletingTheCoverRemovesItsManifestItemAndItsMetaAndListsTheReferencesLeft(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $preview = $operations->deletePreview($this->book, [FileOperationsBook::COVER]);

        $this->assertSame([FileOperationsBook::COVER], $preview['files']);
        $this->assertEqualsCanonicalizing([
            ['path' => FileOperationsBook::COVER_PAGE, 'line' => 3, 'href' => '../Images/cover.jpg', 'target' => FileOperationsBook::COVER],
            ['path' => FileOperationsBook::CHAPTER_1, 'line' => 7, 'href' => '../Images/cover.jpg', 'target' => FileOperationsBook::COVER],
            ['path' => FileOperationsBook::CHAPTER_U, 'line' => 4, 'href' => '../Images/cover.jpg', 'target' => FileOperationsBook::COVER],
            ['path' => FileOperationsBook::STYLE, 'line' => 2, 'href' => '../Images/cover.jpg', 'target' => FileOperationsBook::COVER],
        ], $preview['references'], 'not the package document, whose references go');
        $this->assertSame(FileOperationsBook::opf(), $this->workingFile(FileOperationsBook::OPF_PATH));

        $answer = $operations->delete($this->book, [FileOperationsBook::COVER]);

        $opf = $this->workingFile(FileOperationsBook::OPF_PATH);
        $this->assertStringNotContainsString('cover.jpg', $opf);
        $this->assertStringNotContainsString('<meta name="cover"', $opf);
        $this->assertStringContainsString("<dc:language>it</dc:language>\n  </metadata>", $opf, 'its line goes with it');
        $this->assertSame([FileOperationsBook::COVER], $answer['deleted']);
        $this->assertSame([FileOperationsBook::OPF_PATH], array_column($answer['changed'], 'path'));
        $this->assertSame([FileOperationsBook::COVER], $answer['state']['removed']);
        $this->assertSame(2, $answer['state']['modified_count'], 'the package document and the deleted image');
        $this->assertArrayNotHasKey(FileOperationsBook::COVER, self::filesOf($answer['state']));
        $this->assertSame(FileOperationsBook::coverPage(), $this->workingFile(FileOperationsBook::COVER_PAGE), 'references are not rewritten');
    }

    public function testDeletingAPageRemovesItsItemrefAndItsGuideReference(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->operations($editor)->delete($this->book, [FileOperationsBook::COVER_PAGE, FileOperationsBook::CHAPTER_1]);

        $opf = $this->workingFile(FileOperationsBook::OPF_PATH);
        $this->assertStringNotContainsString('cover-page', $opf);
        $this->assertStringNotContainsString('idref="ch1"', $opf);
        $this->assertStringNotContainsString('<reference', $opf);
        $this->assertStringContainsString("<spine toc=\"ncx\">\n    <itemref idref=\"chu\" properties=\"page-spread-left\"/>\n  </spine>", $opf);
    }

    public function testFilesTheBookNeedsCannotBeDeleted(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        foreach (['mimetype', 'META-INF/container.xml', FileOperationsBook::OPF_PATH, FileOperationsBook::NCX] as $path) {
            try {
                $operations->delete($this->book, [FileOperationsBook::STYLE, $path]);
                $this->fail(sprintf('"%s" was deleted.', $path));
            } catch (EditorException $e) {
                $this->assertStringContainsString($path, $e->getMessage());
            }
        }
        $this->assertSame(FileOperationsBook::style(), $this->workingFile(FileOperationsBook::STYLE), 'nothing deleted');
        $this->assertFalse($this->session->isDirty());
    }

    public function testADeleteMustLeaveAPageInTheSpine(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);
        $pages = [FileOperationsBook::COVER_PAGE, FileOperationsBook::CHAPTER_1, FileOperationsBook::CHAPTER_U];

        foreach (['deletePreview', 'delete'] as $method) {
            try {
                $operations->{$method}($this->book, [...$pages, FileOperationsBook::STYLE]);
                $this->fail(sprintf('%s accepted a spine without pages.', $method));
            } catch (EditorException $e) {
                $this->assertStringContainsString('The spine would have no page left', $e->getMessage());
            }
        }
        $this->assertSame(FileOperationsBook::opf(), $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertFalse($this->session->isDirty());

        $answer = $operations->delete($this->book, [FileOperationsBook::CHAPTER_1, FileOperationsBook::CHAPTER_U]);
        $this->assertSame([FileOperationsBook::CHAPTER_1, FileOperationsBook::CHAPTER_U], $answer['result']['deleted'], 'one page left');
        $this->fixture->cleanup();

        // A spine already without pages does not stop the delete of other files
        $this->setUpBook(fn (EpubFixture $fixture): string => $fixture->create(preg_replace('~<spine toc="ncx">.*</spine>~s', '<spine toc="ncx"></spine>', FileOperationsBook::opf()), FileOperationsBook::entries(), 'library/Series/Book.epub', FileOperationsBook::OPF_PATH));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->assertSame([FileOperationsBook::STYLE], $this->operations($editor)->delete($this->book, [FileOperationsBook::STYLE])['result']['deleted']);
    }

    public function testDeletingInAnEpub3RemovesTheLandmarksAndTheNcxButNotTheNav(): void
    {
        $nav = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE html>
            <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head>
            <body>
            <nav epub:type="toc"><ol><li><a href="Text/chapter1.xhtml">One</a></li><li><a href="Text/chapter2.xhtml">Two</a></li></ol></nav>
            <nav epub:type="landmarks"><ol>
              <li><a epub:type="bodymatter" href="Text/chapter1.xhtml">Start</a></li>
              <li><a epub:type="cover" href="Images/cover.png">Cover</a></li>
            </ol></nav>
            </body></html>

            XML;
        $opf = str_replace(
            ['<item id="font"', '<spine>'],
            ['<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/><item id="font"', '<spine toc="ncx">'],
            EditorBook::opf(),
        );
        $this->setUpBook(fn (EpubFixture $fixture): string => $fixture->create($opf, [EditorBook::NAV => $nav, 'OEBPS/toc.ncx' => FileOperationsBook::ncx()] + EditorBook::entries(), 'library/Series/Book.epub', EditorBook::OPF_PATH));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $preview = $operations->deletePreview($this->book, [EditorBook::CHAPTER_1]);
        $this->assertSame([[EditorBook::NAV, 5]], array_map(static fn (array $reference): array => [$reference['path'], $reference['line']], array_values(array_filter($preview['references'], static fn (array $reference): bool => $reference['path'] === EditorBook::NAV))), 'the table of contents, not the landmark that goes');

        $operations->delete($this->book, [EditorBook::CHAPTER_1, 'OEBPS/toc.ncx']);

        $navAfter = $this->workingFile(EditorBook::NAV);
        $this->assertStringNotContainsString('bodymatter', $navAfter);
        $this->assertStringContainsString('<a epub:type="cover" href="Images/cover.png">Cover</a>', $navAfter);
        $this->assertStringContainsString('<li><a href="Text/chapter1.xhtml">One</a></li>', $navAfter, 'the table of contents is left as it is');
        $this->assertStringContainsString('<spine>', $this->workingFile(EditorBook::OPF_PATH), 'the spine no longer names the NCX');
        $this->assertStringNotContainsString('toc.ncx', $this->workingFile(EditorBook::OPF_PATH));

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('navigation document');
        $operations->delete($this->book, [EditorBook::NAV]);
    }

    public function testAddingFilesToAnEpub3(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $answer = $this->operations($editor)->add($this->book, [
            ['name' => 'OEBPS/Images/new picture.png', 'content' => EpubFixture::PNG],
            ['name' => 'OEBPS/Text/new.xhtml', 'content' => EditorBook::chapter('New')],
            ['name' => 'OEBPS/Text/newer.xhtml', 'content' => EditorBook::chapter('Newer')],
            ['name' => 'OEBPS/Fonts/f.otf', 'content' => 'font'],
        ], after: EditorBook::CHAPTER_2);

        $this->assertSame(['OEBPS/Images/new picture.png', 'OEBPS/Text/new.xhtml', 'OEBPS/Text/newer.xhtml', 'OEBPS/Fonts/f.otf'], $answer['result']['added']);
        $this->assertSame($answer['result']['added'], $answer['added']);
        $opf = $this->workingFile(EditorBook::OPF_PATH);
        $this->assertStringContainsString("<item id=\"font\" href=\"Fonts/serif.woff2\" media-type=\"font/woff2\"/>\n    <item id=\"new_picture.png\" href=\"Images/new%20picture.png\" media-type=\"image/png\"/>\n    <item id=\"new.xhtml\" href=\"Text/new.xhtml\" media-type=\"application/xhtml+xml\"/>", $opf);
        $this->assertStringContainsString('<item id="f.otf" href="Fonts/f.otf" media-type="font/otf"/>', $opf);
        $this->assertStringContainsString("<itemref idref=\"ch2\"/>\n    <itemref idref=\"new.xhtml\"/>\n    <itemref idref=\"newer.xhtml\"/>\n    <itemref idref=\"ch1\"/>", $opf, 'after the page given, in their order');
        $files = self::filesOf($answer['state']);
        $this->assertTrue($files['OEBPS/Text/new.xhtml']['added']);
        $this->assertSame(1, $files['OEBPS/Text/new.xhtml']['spine_index']);
        $this->assertSame('images', $files['OEBPS/Images/new picture.png']['group']);
        $this->assertSame(5, $answer['state']['modified_count'], 'four files and the package document');
    }

    public function testAddedFilesAreChecked(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $this->workspace = new EpubWorkspace($this->fixture->path('share'), maxEntries: 14, maxTotalBytes: 100000);
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $refused = [
            'an existing name' => [[['name' => EditorBook::STYLE, 'content' => 'p {}']], 'already has'],
            'twice' => [[['name' => 'OEBPS/a.css', 'content' => ''], ['name' => 'OEBPS/A.css', 'content' => '']], 'given twice'],
            'a file, then its folder' => [[['name' => 'OEBPS/a.png', 'content' => EpubFixture::PNG], ['name' => 'OEBPS/A.png/b.png', 'content' => EpubFixture::PNG]], 'both a file and a folder'],
            'a folder, then a file of its name' => [[['name' => 'OEBPS/a.png/b.png', 'content' => EpubFixture::PNG], ['name' => 'OEBPS/a.png', 'content' => EpubFixture::PNG]], 'both a file and a folder'],
            'an unknown kind' => [[['name' => 'OEBPS/a.exe', 'content' => '']], 'not ".exe" files'],
            'a second package document' => [[['name' => 'OEBPS/b.opf', 'content' => '']], 'not ".opf" files'],
            'too many files' => [array_map(static fn (int $i): array => ['name' => "OEBPS/$i.css", 'content' => ''], range(1, 5)), 'at most 14 files'],
            'too many bytes' => [[['name' => 'OEBPS/big.css', 'content' => str_repeat('a', 100000)]], 'larger than'],
        ];
        foreach ($refused as $case => [$files, $reason]) {
            try {
                $operations->add($this->book, $files);
                $this->fail(sprintf('Adding %s was accepted.', $case));
            } catch (EditorException $e) {
                $this->assertStringContainsString($reason, $e->getMessage(), $case);
            }
        }
        $this->assertFalse($this->session->isDirty(), 'nothing was added');
        $this->assertSame(EditorBook::opf(), $this->workingFile(EditorBook::OPF_PATH));
        $this->assertSame(array_keys(EditorBook::entries()), array_slice(array_column($this->session->getEntries(), 'name'), 3), 'the list as it was');
    }

    public function testANewXhtmlFileForEachVersion(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->operations($editor)->newXhtml($this->book, 'OEBPS/Text/Section0001.xhtml');

        $page = $this->workingFile('OEBPS/Text/Section0001.xhtml');
        $this->assertStringContainsString("<!DOCTYPE html>\n<html xmlns=\"http://www.w3.org/1999/xhtml\" xmlns:epub=\"http://www.idpf.org/2007/ops\" lang=\"en\" xml:lang=\"en\">", $page);
        $this->assertStringContainsString('<title>Section0001</title>', $page);
        $this->assertTrue((new XmlWellFormednessChecker())->check($page)['well_formed']);
        $this->assertStringEndsWith("<itemref idref=\"Section0001.xhtml\"/>\n  </spine>\n</package>", $this->workingFile(EditorBook::OPF_PATH), 'at the end of the spine');
        $this->fixture->cleanup();

        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->operations($editor)->newXhtml($this->book, 'OEBPS/Text/1.xhtml', after: FileOperationsBook::COVER_PAGE);

        $page = $this->workingFile('OEBPS/Text/1.xhtml');
        $this->assertStringContainsString("<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\" \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\n<html xmlns=\"http://www.w3.org/1999/xhtml\" xml:lang=\"it\">", $page);
        $this->assertTrue((new XmlWellFormednessChecker())->check($page)['well_formed']);
        $this->assertStringContainsString("<itemref idref=\"cover-page\" linear=\"no\"/>\n    <itemref idref=\"x1.xhtml\"/>", $this->workingFile(FileOperationsBook::OPF_PATH), 'an id cannot start with a digit');

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('ends with .xhtml');
        $this->operations($editor)->newXhtml($this->book, 'OEBPS/Text/page.txt');
    }

    public function testTheSpineOrderAndLinear(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $answer = $operations->setSpine($this->book, [
            ['path' => FileOperationsBook::CHAPTER_U, 'linear' => true],
            ['path' => FileOperationsBook::CHAPTER_1, 'linear' => false],
            ['path' => FileOperationsBook::COVER_PAGE, 'linear' => true],
        ]);

        $this->assertStringContainsString("<spine toc=\"ncx\">\n    <itemref idref=\"chu\" properties=\"page-spread-left\"/>\n    <itemref idref=\"ch1\" linear=\"no\"/>\n    <itemref idref=\"cover-page\"/>\n  </spine>", $this->workingFile(FileOperationsBook::OPF_PATH), 'the itemrefs moved, with their attributes');
        $this->assertSame([FileOperationsBook::CHAPTER_U, FileOperationsBook::CHAPTER_1, FileOperationsBook::COVER_PAGE], $answer['result']['spine']);
        $this->assertSame([FileOperationsBook::CHAPTER_U, FileOperationsBook::CHAPTER_1, FileOperationsBook::COVER_PAGE], array_slice(array_column($answer['state']['files'], 'path'), 0, 3));
        $this->assertFalse(self::filesOf($answer['state'])[FileOperationsBook::CHAPTER_1]['linear']);

        // Out of the spine, and back at the end
        $operations->setSpine($this->book, [['path' => FileOperationsBook::CHAPTER_1, 'linear' => true]]);
        $answer = $operations->setSpine($this->book, [['path' => FileOperationsBook::CHAPTER_1, 'linear' => true], ['path' => FileOperationsBook::CHAPTER_U, 'linear' => true]]);
        $this->assertStringContainsString("<spine toc=\"ncx\">\n    <itemref idref=\"ch1\"/>\n    <itemref idref=\"chu\"/>\n  </spine>", $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertNull(self::filesOf($answer['state'])[FileOperationsBook::COVER_PAGE]['spine_index']);

        foreach ([
            [[['path' => FileOperationsBook::STYLE, 'linear' => true]], 'not a page'],
            [[['path' => FileOperationsBook::CHAPTER_1, 'linear' => true], ['path' => FileOperationsBook::CHAPTER_1, 'linear' => true]], 'twice'],
        ] as [$spine, $reason]) {
            try {
                $operations->setSpine($this->book, $spine);
                $this->fail('A wrong spine was accepted.');
            } catch (EditorException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
    }

    public function testTheSpineKeepsItsPagesOfAnotherMediaTypeAndTheItemrefsThePageCannotSend(): void
    {
        $opf = str_replace(
            ['href="Text/cover.xhtml" media-type="application/xhtml+xml"', '<item id="css"', '<spine toc="ncx">', '<itemref idref="ch1"/>'],
            ['href="Text/cover.xhtml" media-type="text/x-oeb1-document"', "<item id=\"gone\" href=\"Text/gone.xhtml\" media-type=\"application/xhtml+xml\"/>\n    <item id=\"css\"", "<spine toc=\"ncx\">\n    <itemref idref=\"nothing\"/>", "<itemref idref=\"ch1\"/>\n    <itemref idref=\"gone\"/>"],
            FileOperationsBook::opf(),
        );
        $this->setUpBook(fn (EpubFixture $fixture): string => $fixture->create($opf, FileOperationsBook::entries(), 'library/Series/Book.epub', FileOperationsBook::OPF_PATH));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        // The cover page, declared as an OEB 1 document, is in the spine: the spine sent with it is accepted
        $operations->setSpine($this->book, [
            ['path' => FileOperationsBook::CHAPTER_U, 'linear' => true],
            ['path' => FileOperationsBook::CHAPTER_1, 'linear' => true],
            ['path' => FileOperationsBook::COVER_PAGE, 'linear' => false],
        ]);

        $this->assertStringContainsString("<spine toc=\"ncx\">\n    <itemref idref=\"nothing\"/>\n    <itemref idref=\"chu\" properties=\"page-spread-left\"/>\n    <itemref idref=\"ch1\"/>\n    <itemref idref=\"gone\"/>\n    <itemref idref=\"cover-page\" linear=\"no\"/>\n  </spine>", $this->workingFile(FileOperationsBook::OPF_PATH), 'the itemrefs without a page stay after the itemref before them');

        $operations->setSpine($this->book, [['path' => FileOperationsBook::CHAPTER_U, 'linear' => true], ['path' => FileOperationsBook::COVER_PAGE, 'linear' => false]]);

        $this->assertStringContainsString("<spine toc=\"ncx\">\n    <itemref idref=\"nothing\"/>\n    <itemref idref=\"chu\" properties=\"page-spread-left\"/>\n    <itemref idref=\"gone\"/>\n    <itemref idref=\"cover-page\" linear=\"no\"/>\n  </spine>", $this->workingFile(FileOperationsBook::OPF_PATH), 'after the one before it that stays');

        // A file of another media type that is not in the spine still cannot go there
        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('not a page');
        $operations->setSpine($this->book, [['path' => FileOperationsBook::CHAPTER_U, 'linear' => true], ['path' => FileOperationsBook::STYLE, 'linear' => true]]);
    }

    public function testTheCoverOfAnEpub2AndOfAnEpub3(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $answer = $this->operations($editor)->setCover($this->book, FileOperationsBook::PICTURE);

        $this->assertSame(FileOperationsBook::PICTURE, $answer['result']['cover']);
        $this->assertStringContainsString('<meta name="cover" content="pic"/>', $this->workingFile(FileOperationsBook::OPF_PATH));
        $this->assertStringNotContainsString('cover-image', $this->workingFile(FileOperationsBook::OPF_PATH), 'EPUB 2 has no such property');
        $this->fixture->cleanup();

        // An EPUB 3 with both marks: both move
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);
        $operations->add($this->book, [['name' => 'OEBPS/Images/front.jpg', 'content' => EpubFixture::JPEG]]);

        $operations->setCover($this->book, 'OEBPS/Images/front.jpg');

        $opf = $this->workingFile(EditorBook::OPF_PATH);
        $this->assertStringContainsString('<item id="cover" href="Images/cover.png" media-type="image/png"/>', $opf);
        $this->assertStringContainsString('<item id="front.jpg" href="Images/front.jpg" media-type="image/jpeg" properties="cover-image"/>', $opf);
        $this->assertStringContainsString('<meta name="cover" content="front.jpg"/>', $opf);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('not an image');
        $operations->setCover($this->book, EditorBook::STYLE);
    }

    public function testAnEpub2WithoutCoverMetaGetsOne(): void
    {
        $this->setUpBook(fn (EpubFixture $fixture): string => $fixture->create(str_replace('<meta name="cover" content="cover"/>', '', FileOperationsBook::opf()), FileOperationsBook::entries(), 'library/Series/Book.epub', FileOperationsBook::OPF_PATH));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $this->operations($editor)->setCover($this->book, FileOperationsBook::COVER);

        $opf = $this->workingFile(FileOperationsBook::OPF_PATH);
        $this->assertStringContainsString("<dc:language>it</dc:language>\n    <meta name=\"cover\" content=\"cover\"/>", $opf);
        $this->assertStringNotContainsString('xmlns="http://www.idpf.org/2007/opf" name="cover"', $opf, 'in the namespace of the package, declared once');
    }

    public function testAddRemoveAndRenameGoThroughSaveAndTheAnchorsFollowTheRenames(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);
        $operations->add($this->book, [['name' => 'OEBPS/Images/new.png', 'content' => EpubFixture::PNG]]);
        $operations->delete($this->book, [EditorBook::FONT]);
        $operations->rename($this->book, [['from' => EditorBook::CHAPTER_1, 'to' => 'OEBPS/Text/one.xhtml']]);
        $this->assertSame([], $this->anchorRenames, 'not before the Save');

        $result = $editor->save($this->book, false);

        $this->assertTrue($result['saved']);
        $this->assertSame([], $result['warnings']);
        $this->assertSame([[EditorBook::CHAPTER_1 => 'OEBPS/Text/one.xhtml']], $this->anchorRenames);
        $entries = $this->zipEntries();
        $this->assertSame([
            'mimetype', 'META-INF/container.xml', EditorBook::OPF_PATH, 'OEBPS/Text/one.xhtml', EditorBook::CHAPTER_2, EditorBook::CHAPTER_3,
            EditorBook::STYLE, EditorBook::COVER, EditorBook::NAV, EditorBook::EXTRA, 'OEBPS/Images/new.png',
        ], array_keys($entries), 'the renamed file at its place, the new one at the end, mimetype first');
        $this->assertSame(EpubFixture::PNG, $entries['OEBPS/Images/new.png']);
        $this->assertStringContainsString('href="Text/one.xhtml"', $entries[EditorBook::OPF_PATH]);
        $this->assertSame(array_keys($entries), array_column($this->session->getEntries(), 'name'));
        $this->assertSame([], array_filter(array_column($this->session->getEntries(), 'original')));
        $this->assertSame([], $this->session->getRemoved());
        $this->assertSame(0, $result['state']['modified_count']);
        $this->assertSame([], $result['state']['removed']);
        $this->assertTrue($editor->close($this->book), 'nothing left to save');
    }

    public function testAnchorsThatCannotFollowAreAWarningOfTheSave(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->operations($editor)->rename($this->book, [['from' => EditorBook::STYLE, 'to' => 'OEBPS/Styles/main.css']]);
        $this->anchorsFail = true;

        $result = $editor->save($this->book, false);

        $this->assertTrue($result['saved']);
        $this->assertStringContainsString('could not follow them', $result['warnings'][0]);
        $this->assertSame([], $this->session->getRemoved());
    }

    public function testDiscardLeavesTheAnchorsAndTheBookAsTheyWere(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $before = file_get_contents($this->epub);
        $this->operations($editor)->rename($this->book, [['from' => EditorBook::CHAPTER_1, 'to' => 'OEBPS/Text/one.xhtml']]);

        $editor->discard($this->book);

        $this->assertSame([], $this->anchorRenames);
        $this->assertSame($before, file_get_contents($this->epub));
    }

    public function testUndoneOperationsLeaveNothingToSaveOrClose(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);

        $operations->rename($this->book, [['from' => EditorBook::COVER, 'to' => 'OEBPS/Images/front.png']]);
        $this->assertFalse($editor->close($this->book), 'a rename is a change');
        $operations->rename($this->book, [['from' => 'OEBPS/Images/front.png', 'to' => EditorBook::COVER]]);

        $state = $editor->getState($this->book);
        $this->assertSame(0, $state['modified_count']);
        $this->assertFalse($state['dirty'], 'the "unsaved changes" sign goes away');
        $save = $editor->save($this->book, false);
        $this->assertFalse($save['saved']);
        $this->assertTrue($editor->close($this->book));
    }

    public function testAnAddedFileDeletedAgainIsNothingToSave(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $operations = $this->operations($editor);
        // No manifest change: the image is added, then deleted, with the package document back as it was
        $operations->add($this->book, [['name' => 'OEBPS/Images/new.png', 'content' => EpubFixture::PNG]]);
        $this->assertFalse($editor->close($this->book));

        $answer = $operations->delete($this->book, ['OEBPS/Images/new.png']);

        $this->assertSame(['OEBPS/Images/new.png'], $answer['deleted']);
        $this->assertSame([], $this->session->getRemoved());
        $this->assertSame(0, $answer['state']['modified_count']);
        $this->assertTrue($editor->close($this->book));
    }

    public function testTheListIsStoredEvenWhenAChangeFailsHalfway(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        try {
            $editor->change($this->book, 'test', function (EpubWorkingCopy $copy): void {
                $copy->add('OEBPS/Images/new.png', EpubFixture::PNG);
                $copy->remove(EditorBook::FONT);
                throw new \RuntimeException('Something went wrong after.');
            });
            $this->fail('The exception was lost.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Something went wrong after.', $e->getMessage());
        }

        // The session knows what is on disk: the next state and the Save see the same files
        $this->assertContains('OEBPS/Images/new.png', array_column($this->session->getEntries(), 'name'));
        $this->assertNotContains(EditorBook::FONT, array_column($this->session->getEntries(), 'name'));
        $this->assertSame([EditorBook::FONT], $this->session->getRemoved());
        $this->assertTrue($this->session->isDirty());
        $this->assertSame(['recreate'], $this->published);
        $this->assertTrue($editor->save($this->book, false)['saved']);
        $this->assertArrayHasKey('OEBPS/Images/new.png', $this->zipEntries());
    }

    public function testTheOperationsNeedAPackageThatParses(): void
    {
        $this->setUpBook(EditorBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $editor->writeFile($this->book, EditorBook::OPF_PATH, '<package', sha1(EditorBook::opf()));

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('does not parse');
        $this->operations($editor)->rename($this->book, [['from' => EditorBook::STYLE, 'to' => 'OEBPS/a.css']]);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sortedList(array $names): array
    {
        sort($names);

        return $names;
    }
}
