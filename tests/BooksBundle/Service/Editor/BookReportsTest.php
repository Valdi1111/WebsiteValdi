<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Service\Editor\BookReports;
use App\BooksBundle\Service\Editor\EpubReferences;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * The reports (README §6.16) on a book open in the editor (ReportsBook, an EPUB 3; FileOperationsBook, an EPUB 2), with
 * the real editor, references and checker on a temporary library:
 * - broken links: a missing file, a fragment the page lacks, a link of a page to itself, at the editor's line and
 *   column (byte order mark, CRLF, an emoji); what is no link or no id (#top, an EPUB CFI, a site, comments, scripts);
 *   fragments of a page that is not well-formed listed as not checked; the cap;
 * - unused files: what the package uses without a link (spine, nav, NCX, cover, guide, fallback, media overlay,
 *   meta cover, spine toc), files used only by unused files; a used file that cannot be read, is not well-formed or
 *   declares entities of its own makes the list unsure, an unused one does not, and so do a spine item the scan cannot
 *   read and other renditions; a name a used file holds without a reference (image-set(), longdesc, a script) makes
 *   its file maybe used; a spine item in XML is a page (its classes, its ids); no list without a package that parses;
 * - classes: unused (style sheets, <style>, @media, :not(), selector lists) and undefined (pages and SVG); a page that
 *   cannot be read makes them unsure.
 */
class BookReportsTest extends TestCase
{
    use EditorTestHarness;

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testBrokenLinksAtTheLineAndColumnTheEditorShows(): void
    {
        $report = $this->report();

        $chapter1 = preg_split('/\r\n/', substr(ReportsBook::chapter1(), 3));
        $nav = explode("\n", ReportsBook::nav());
        $this->assertSame([
            [ReportsBook::CHAPTER_1, 5, self::column($chapter1[4], 'ch2.xhtml#nope'), 'ch2.xhtml#nope', ReportsBook::CHAPTER_2, 'missing_fragment'],
            [ReportsBook::CHAPTER_1, 6, 17, '../Images/missing.png', 'OEBPS/Images/missing.png', 'missing_file'],
            [ReportsBook::CHAPTER_1, 6, self::column($chapter1[5], '#gone'), '#gone', ReportsBook::CHAPTER_1, 'missing_fragment'],
            [ReportsBook::NAV, 7, self::column($nav[6], 'Text/ch2.xhtml#nowhere'), 'Text/ch2.xhtml#nowhere', ReportsBook::CHAPTER_2, 'missing_fragment'],
        ], array_map(static fn (array $row): array => [$row['path'], $row['line'], $row['column'], $row['href'], $row['target'], $row['reason']], $report['links']['broken']['rows']));
        $this->assertSame(17, self::column($chapter1[5], '../Images/missing.png'), 'the emoji counts two UTF-16 units');
        $this->assertSame(['total' => 4, 'capped' => false], array_intersect_key($report['links']['broken'], ['total' => 0, 'capped' => 0]));
        $this->assertSame('Link to "../Images/missing.png": the book has no file "OEBPS/Images/missing.png".', $report['links']['broken']['rows'][1]['message']);
        $this->assertSame('Link to "#gone": this file has no element with the id "gone".', $report['links']['broken']['rows'][2]['message']);
        $this->assertSame([], $report['links']['not_checked']['rows'], '#start, the <a name="old">, #top, the CFI and the site are fine; comments and scripts hold no links');
        $this->assertSame([], $report['skipped']);
        $this->assertSame([], $report['not_well_formed']);
    }

    public function testTheFragmentsOfAPageThatIsNotWellFormedAreNotChecked(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::NOTES, str_replace('</p>', '', ReportsBook::notes()));

        $report = $this->reports($editor)->reports($this->book);

        $this->assertSame([[ReportsBook::CHAPTER_2, 'notes.xhtml#n1', 'not_checked']], array_map(static fn (array $row): array => [$row['path'], $row['href'], $row['reason']], $report['links']['not_checked']['rows']));
        $this->assertSame('Link to "notes.xhtml#n1": not checked, "OEBPS/Text/notes.xhtml" is not well-formed.', $report['links']['not_checked']['rows'][0]['message']);
        $this->assertSame([ReportsBook::NOTES], $report['not_well_formed']);
        $this->assertFalse($report['files']['certain'], 'a used page that is not well-formed may hide references');
        $this->assertSame([ReportsBook::NOTES], array_column($report['files']['unread'], 'path'));
        $this->assertFalse($report['classes']['certain']);
    }

    public function testTheBrokenLinksAreCapped(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $images = '';
        for ($index = 0; $index <= BookReports::MAX_ROWS; $index++) {
            $images .= sprintf('<img src="../Images/none%d.png" alt=""/>', $index);
        }
        $this->writeWorkingFile(ReportsBook::NOTES, ReportsBook::page('Notes', '<p id="n1">' . $images . '</p>'));

        $broken = $this->reports($editor)->reports($this->book)['links']['broken'];

        $this->assertCount(BookReports::MAX_ROWS, $broken['rows']);
        $this->assertSame(BookReports::MAX_ROWS + 5, $broken['total'], 'the four of the book and the 1001 images');
        $this->assertTrue($broken['capped']);
    }

    public function testUnusedFilesAreThoseNothingUsed(): void
    {
        $files = $this->report()['files'];

        $this->assertTrue($files['available']);
        $this->assertTrue($files['certain']);
        $this->assertSame([], $files['unread']);
        $this->assertSame([], $files['maybe_used']);
        // Used without a link: the nav, the NCX (by its media type), the cover, the colophon (the guide), pic.png (the
        // fallback of pic.svg), the SMIL (the media overlay of chapter 1) and its audio; through links: notes (out of
        // the spine), the style sheets, the background, the font of an @import-ed style sheet
        $this->assertSame([
            ReportsBook::ORPHAN,
            ReportsBook::UNUSED_STYLE,
            ReportsBook::ORPHAN_IMAGE,
            ReportsBook::UNUSED_IMAGE,
            ReportsBook::UNUSED_FONT,
            ReportsBook::SCRIPT,
            ReportsBook::STRAY,
        ], array_column($files['unused'], 'path'), 'never mimetype, META-INF, the package document');
        $byPath = array_column($files['unused'], null, 'path');
        $this->assertSame([ReportsBook::ORPHAN], $byPath[ReportsBook::ORPHAN_IMAGE]['referenced_by'], 'used only by an unused page');
        $this->assertSame([], $byPath[ReportsBook::ORPHAN]['referenced_by']);
        $this->assertSame(['path' => ReportsBook::UNUSED_FONT, 'media_type' => 'font/ttf', 'size' => 96, 'referenced_by' => []], $byPath[ReportsBook::UNUSED_FONT]);
        $this->assertSame('text/plain', $byPath[ReportsBook::STRAY]['media_type'], 'a file the manifest does not list');
    }

    public function testAPageLinkingToItselfDoesNotUseItself(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::ORPHAN, ReportsBook::page('Orphan', '<p id="a"><a href="orphan.xhtml#a">self</a></p>'));

        $unused = $this->reports($editor)->reports($this->book)['files']['unused'];

        $this->assertSame([], array_column($unused, null, 'path')[ReportsBook::ORPHAN]['referenced_by'], 'its link to itself is no use');
    }

    public function testAUsedFileThatCannotBeReadMakesTheUnusedFilesUnsure(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::CHAPTER_2, str_replace('Two</h2>', "Tw\xF6</h2>", ReportsBook::chapter2()));

        $report = $this->reports($editor)->reports($this->book);

        $this->assertFalse($report['files']['certain']);
        $this->assertSame([['path' => ReportsBook::CHAPTER_2, 'reason' => 'Not UTF-8: its links were not read.']], $report['files']['unread']);
        $this->assertContains(['path' => ReportsBook::CHAPTER_2, 'reason' => 'Not UTF-8: its links were not read.'], $report['skipped']);
        $this->assertFalse($report['classes']['certain'], 'its classes are not known');
        $this->assertSame([ReportsBook::CHAPTER_2], array_column($report['classes']['unread'], 'path'));
        $notChecked = array_map(static fn (array $row): array => [$row['path'], $row['href']], $report['links']['not_checked']['rows']);
        $this->assertSame([[ReportsBook::CHAPTER_1, 'ch2.xhtml#sec2'], [ReportsBook::CHAPTER_1, 'ch2.xhtml#nope'], [ReportsBook::NAV, 'Text/ch2.xhtml#sec2'], [ReportsBook::NAV, 'Text/ch2.xhtml#nowhere']], $notChecked);
    }

    public function testAnUnusedFileThatCannotBeReadLeavesTheOthersSure(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::ORPHAN, "<p>\xF6</p>");

        $report = $this->reports($editor)->reports($this->book);

        $this->assertTrue($report['files']['certain'], 'what an unused file refers to is unused all the same');
        $this->assertContains(ReportsBook::ORPHAN, array_column($report['files']['unused'], 'path'));
        $this->assertFalse($report['classes']['certain'], 'a page that is not read may use any class');
    }

    public function testANameAUsedFileHoldsWithoutAReferenceMakesItsFileMaybeUsed(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        // image-set() strings, longdesc and a script are no references the patterns see
        $this->writeWorkingFile(ReportsBook::STYLE, ReportsBook::style() . "p { background-image: image-set(\"../Images/unused.png\" 1x) }\n");
        $this->writeWorkingFile(ReportsBook::NOTES, ReportsBook::page('Notes', '<p id="n1"><img src="../Images/bg.png" longdesc="orphan.xhtml" alt=""/><script src="../Misc/script.js"></script></p>'));
        $this->writeWorkingFile(ReportsBook::SCRIPT, "fetch('../STRAY.TXT');\n");

        $files = $this->reports($editor)->reports($this->book)['files'];

        $this->assertTrue($files['certain']);
        $this->assertSame([ReportsBook::UNUSED_STYLE, ReportsBook::ORPHAN_IMAGE, ReportsBook::UNUSED_FONT], array_column($files['unused'], 'path'), 'zip order; the script is used now');
        $this->assertSame([
            [ReportsBook::ORPHAN, [ReportsBook::NOTES]],
            [ReportsBook::UNUSED_IMAGE, [ReportsBook::STYLE]],
            [ReportsBook::STRAY, [ReportsBook::SCRIPT]],
        ], array_map(static fn (array $file): array => [$file['path'], $file['mentioned_by']], $files['maybe_used']), 'the name in any letter case, in a script too');
    }

    public function testABookWithOtherRenditionsIsNotSure(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile('META-INF/container.xml', str_replace('</rootfiles>', '<rootfile full-path="OEBPS/fixed.opf" media-type="application/oebps-package+xml"/></rootfiles>', EpubFixture::container(ReportsBook::OPF_PATH)));

        $files = $this->reports($editor)->reports($this->book)['files'];

        $this->assertFalse($files['certain']);
        $this->assertSame([['path' => 'META-INF/container.xml', 'reason' => 'The book has 2 renditions: only the first one is followed.']], $files['unread']);
        $this->assertNotSame([], $files['unused'], 'listed, not offered');
    }

    public function testASpineItemTheScanCannotReadMakesTheListUnsure(): void
    {
        $this->setUpBook(static fn (EpubFixture $fixture): string => self::createReportsBook($fixture, '<item id="dtb" href="Text/book.dtb" media-type="application/x-dtbook+xml"/>', '<itemref idref="dtb"/>', ['OEBPS/Text/book.dtb' => '<dtbook><img src="../Images/unused.png"/></dtbook>']));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $report = $this->reports($editor)->reports($this->book);

        $this->assertFalse($report['files']['certain'], 'what it uses is not known');
        $reason = 'Not read: its links, ids and classes cannot be read (application/x-dtbook+xml).';
        $this->assertSame([['path' => 'OEBPS/Text/book.dtb', 'reason' => $reason]], $report['files']['unread']);
        $this->assertFalse($report['classes']['certain'], 'nor what classes it uses');
        $this->assertContains(['path' => 'OEBPS/Text/book.dtb', 'reason' => $reason], $report['skipped']);
    }

    public function testASpineItemInXmlIsAPage(): void
    {
        $page = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>X</title></head>\n<body><p id=\"x\" class=\"unused-rule xml-only\"><a href=\"#nowhere\">x</a></p></body></html>\n";
        $this->setUpBook(static fn (EpubFixture $fixture): string => self::createReportsBook($fixture, '<item id="chx" href="Text/ch3.xml" media-type="application/xml"/>', '<itemref idref="chx"/>', ['OEBPS/Text/ch3.xml' => $page]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $report = $this->reports($editor)->reports($this->book);

        $this->assertTrue($report['classes']['certain']);
        $this->assertNotContains('unused-rule', array_column($report['classes']['unused']['rows'], 'class'), 'used by the XML page');
        $this->assertContains(['xml-only', 'OEBPS/Text/ch3.xml'], array_map(static fn (array $row): array => [$row['class'], $row['path']], $report['classes']['undefined']['rows']));
        $this->assertContains(['OEBPS/Text/ch3.xml', '#nowhere', 'missing_fragment'], array_map(static fn (array $row): array => [$row['path'], $row['href'], $row['reason']], $report['links']['broken']['rows']));
    }

    public function testAPageThatDeclaresEntitiesOfItsOwnIsNotReadForSure(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::NOTES, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE html [ <!ENTITY pic \"../Images/unused.png\"> ]>\n<html xmlns=\"http://www.w3.org/1999/xhtml\"><head><title>Notes</title></head>\n<body><p id=\"n1\"><img src=\"&pic;\" alt=\"\"/></p></body></html>\n");

        $report = $this->reports($editor)->reports($this->book);

        $reason = 'It declares entities of its own (<!ENTITY>): its links, ids and classes are not read for sure.';
        $this->assertSame([['path' => ReportsBook::NOTES, 'reason' => $reason]], $report['files']['unread']);
        $this->assertFalse($report['files']['certain']);
        $this->assertSame([['path' => ReportsBook::NOTES, 'reason' => $reason]], $report['classes']['unread']);
        $this->assertSame([[ReportsBook::CHAPTER_2, 'notes.xhtml#n1']], array_map(static fn (array $row): array => [$row['path'], $row['href']], $report['links']['not_checked']['rows']));
    }

    public function testWithoutAPackageThatParsesThereIsNoListOfUnusedFiles(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::OPF_PATH, '<package');

        $report = $this->reports($editor)->reports($this->book);

        $this->assertFalse($report['files']['available']);
        $this->assertSame([], $report['files']['unused']);
        $this->assertStringContainsString('package document does not parse', (string) $report['files']['reason']);
        $this->assertContains('ch2.xhtml#nope', array_column($report['links']['broken']['rows'], 'href'), 'the other reports go on');
    }

    public function testAnEpub2UsesItsCoverMetaItsNcxAndItsGuide(): void
    {
        $this->setUpBook(FileOperationsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        $report = $this->reports($editor)->reports($this->book);

        $this->assertSame([], $report['files']['unused']);
        $this->assertTrue($report['files']['certain']);
        $this->assertSame([], $report['links']['broken']['rows'], 'URL-encoded and XML-escaped names, fragments of the guide and the NCX');
        $this->assertSame([], $report['links']['not_checked']['rows']);

        // Without the pages that show it, the cover is still used by <meta name="cover">
        $this->writeWorkingFile(FileOperationsBook::COVER_PAGE, ReportsBook::page('Cover'));
        $this->writeWorkingFile(FileOperationsBook::CHAPTER_1, str_replace(', ../Images/cover.jpg 2x', '', FileOperationsBook::chapter1()));
        $this->writeWorkingFile(FileOperationsBook::CHAPTER_U, str_replace('background: url(../Images/cover.jpg)', 'color: red', FileOperationsBook::chapterU()));
        $this->writeWorkingFile(FileOperationsBook::STYLE, str_replace("body { background: url('../Images/cover.jpg') }\n", '', FileOperationsBook::style()));
        $this->assertSame([], $this->reports($editor)->reports($this->book)['files']['unused']);
    }

    public function testUnusedAndUndefinedClasses(): void
    {
        $classes = $this->report()['classes'];

        $this->assertTrue($classes['certain']);
        $this->assertSame([
            ['inline-unused', ReportsBook::CHAPTER_2, 5, 1],
            ['unused-rule', ReportsBook::STYLE, 4, 1],
            ['print-only', ReportsBook::STYLE, 6, 3],
            ['never', ReportsBook::STYLE, 8, 7],
            ['never2', ReportsBook::STYLE, 9, 7],
            ['lonely', ReportsBook::UNUSED_STYLE, 1, 1],
        ], array_map(static fn (array $row): array => [$row['class'], $row['path'], $row['line'], $row['column']], $classes['unused']['rows']), 'spine order, then zip order');
        $this->assertSame([
            ['no-rule', ReportsBook::CHAPTER_2, 9, 2],
            ['svg-class', ReportsBook::PICTURE_SVG, 1, 1],
        ], array_map(static fn (array $row): array => [$row['class'], $row['path'], $row['line'], $row['count']], $classes['undefined']['rows']), 'not the classes of comments and scripts');
        $this->assertSame(self::column(explode("\n", ReportsBook::chapter2())[8], 'no-rule'), $classes['undefined']['rows'][0]['column']);
        $this->assertSame(6, $classes['used'], 'intro, big, used, no-rule, inline-used, svg-class');
        $this->assertSame(10, $classes['defined'], 'intro, unused-rule, print-only, never, big, never2, lonely, inline-unused, used, inline-used');
        $this->assertSame([], $classes['style_problems']);
    }

    public function testAStyleSheetCssReadsWronglyIsReported(): void
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $this->writeWorkingFile(ReportsBook::UNUSED_STYLE, ".lonely { color: green }\n.open { content: \"x\n}\n.last { color: red\n");

        $problems = $this->reports($editor)->reports($this->book)['classes']['style_problems'];

        $this->assertSame([
            [ReportsBook::UNUSED_STYLE, 2, 20, 'A string is cut by a line break.'],
            [ReportsBook::UNUSED_STYLE, 5, 1, 'A block is not closed at the end of the style sheet.'],
        ], array_map(static fn (array $problem): array => [$problem['path'], $problem['line'], $problem['column'], $problem['message']], $problems));
    }

    public function testTheScriptsAreListed(): void
    {
        $report = $this->report();

        $this->assertSame([ReportsBook::SCRIPT], $report['scripts']);
        $this->assertSame([ReportsBook::CHAPTER_1], $report['inline_scripts'], 'a <script> with code in it');
    }

    public function testTheReportsNeedASession(): void
    {
        $this->setUpBook(ReportsBook::create(...));

        $this->expectException(EditorNotFoundException::class);
        $this->reports($this->editor())->reports($this->book);
    }

    /**
     * The reports of ReportsBook as it is.
     *
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $this->setUpBook(ReportsBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        return $this->reports($editor)->reports($this->book);
    }

    private function reports(\App\BooksBundle\Service\Editor\BookEditor $editor): BookReports
    {
        return new BookReports($editor, new EpubReferences(new XmlWellFormednessChecker()), new XmlWellFormednessChecker());
    }

    /**
     * ReportsBook with more manifest items, itemrefs and entries.
     *
     * @param array<string, string> $entries
     */
    private static function createReportsBook(EpubFixture $fixture, string $items, string $itemrefs, array $entries): string
    {
        $opf = str_replace(['</manifest>', '</spine>'], [$items . "\n  </manifest>", $itemrefs . "\n  </spine>"], ReportsBook::opf());

        return $fixture->create($opf, ReportsBook::entries() + $entries, 'library/Series/Book.epub', ReportsBook::OPF_PATH);
    }

    /**
     * Writes a file of the working copy directly, as a write of the editor leaves it.
     */
    private function writeWorkingFile(string $name, string $content): void
    {
        file_put_contents($this->workspace->getContentDir(self::BOOK_ID) . '/' . $name, $content);
    }

    /**
     * The column of the first occurrence of $needle in a line: UTF-16 units before it, plus one.
     */
    private static function column(string $line, string $needle): int
    {
        $position = strpos($line, $needle);
        self::assertNotFalse($position, sprintf('"%s" is not in the line', $needle));

        return intdiv(strlen(mb_convert_encoding(substr($line, 0, $position), 'UTF-16LE', 'UTF-8')), 2) + 1;
    }
}
