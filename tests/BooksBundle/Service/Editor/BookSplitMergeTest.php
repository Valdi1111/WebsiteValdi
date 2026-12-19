<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\BookFileOperations;
use App\BooksBundle\Service\Editor\BookSplitMerge;
use App\BooksBundle\Service\Editor\EpubReferences;
use App\BooksBundle\Service\Editor\XmlWellFormednessChecker;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\TestCase;

/**
 * The split at the cursor and the merge of pages (README §6.18) on an EPUB 3 book (SplitMergeBook), with the real
 * editor on a temporary library:
 * - split: the cut in nested elements (closed and opened again, without their ids), the cursor moved out of a tag, a
 *   comment or a reference, byte order mark and Windows line breaks kept, characters outside the BMP before the
 *   cursor, the links of the other files, the nav, the NCX and the guide that follow the ids that moved, the links to
 *   a place of the page in both parts, the manifest, spine and properties of the new page (scripted with a head that
 *   both copy, or without any <script>), the name taken, and what refuses a split;
 * - merge: the order of the spine, the ids of the parts (added or kept), the links with and without a fragment (the
 *   guide and the landmarks too, those that then say the same as another one dropped), the links of a part to its own
 *   <body>, a page of another folder, the manifest and spine after it, the warnings about what is lost, the namespace
 *   prefixes declared on the first page, the ids in more than one page, the entities the first page cannot use, and
 *   what refuses a merge;
 * - the package document loaded before anything is written;
 * - the cursor converted to a byte offset and back.
 */
class BookSplitMergeTest extends TestCase
{
    use EditorTestHarness;

    private const string NEW_PAGE = 'OEBPS/Text/chapter1_1.xhtml';

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testASplitInNestedElementsClosesAndReopensThemAndTheLinksFollowTheIds(): void
    {
        // A guide reference to the picture, which moves
        $opf = str_replace('</guide>', "  <reference type=\"loi\" title=\"Pictures\" href=\"Text/chapter1.xhtml#pic\"/>\n  </guide>", SplitMergeBook::opf());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [], $opf));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);
        // Right after the emoji: two UTF-16 units on a line of a page with a byte order mark and "\r\n"
        [$line, $column] = self::cursor(SplitMergeBook::chapter1(), 'emphasis 😀');

        $preview = $service->splitPreview($this->book, SplitMergeBook::CHAPTER_1, $line, $column);

        $this->assertSame(SplitMergeBook::CHAPTER_1, $preview['path']);
        $this->assertSame(sha1(SplitMergeBook::chapter1()), $preview['etag']);
        $this->assertSame(self::NEW_PAGE, $preview['new_path']);
        $this->assertSame([13, $column], [$preview['line'], $preview['column']]);
        $this->assertSame(['div', 'p', 'em'], $preview['reopened']);
        $this->assertSame(2, $preview['moved_ids'], 'p3 and pic');
        $this->assertEqualsCanonicalizing([
            ['path' => SplitMergeBook::NAV, 'references' => 2],
            ['path' => SplitMergeBook::NCX, 'references' => 1],
            ['path' => SplitMergeBook::CHAPTER_2, 'references' => 1],
            ['path' => SplitMergeBook::OPF_PATH, 'references' => 1],
        ], $preview['files'], 'the guide; not the two parts, written whole');
        $this->assertSame([], $preview['not_well_formed']);
        $this->assertSame(SplitMergeBook::chapter1(), $this->workingFile(SplitMergeBook::CHAPTER_1), 'the preview writes nothing');
        $this->assertFalse($this->session->isDirty());

        $answer = $service->split($this->book, SplitMergeBook::CHAPTER_1, $preview['etag'], $line, $column);

        $chapter1 = SplitMergeBook::chapter1();
        $cut = strpos($chapter1, 'emphasis 😀') + strlen('emphasis 😀');
        // The first part: the elements open at the cut closed, "#p3" now in the new page
        $part1 = str_replace('<a href="#p3">', '<a href="chapter1_1.xhtml#p3">', substr($chapter1, 0, $cut)) . "</em></p></div>\r\n</body>\r\n</html>\r\n";
        // The second part: the same bytes before <body>, the body and the open elements without their ids, "#p1"
        // now in the first page
        $part2 = substr($chapter1, 0, strpos($chapter1, '<body')) . "<body class=\"chapter\">\r\n<div class=\"wrap\"><p><em>"
            . str_replace('<a href="#p1">', '<a href="chapter1.xhtml#p1">', substr($chapter1, $cut));
        $this->assertSame($part1, $this->workingFile(SplitMergeBook::CHAPTER_1), 'byte order mark and line breaks kept');
        $this->assertSame($part2, $this->workingFile(self::NEW_PAGE));
        $checker = new XmlWellFormednessChecker();
        $this->assertTrue($checker->check((string) EpubText::decode($part1)?->text)['well_formed']);
        $this->assertTrue($checker->check((string) EpubText::decode($part2)?->text)['well_formed']);

        // The other files: only the links whose id moved
        $this->assertSame(str_replace('href="chapter1.xhtml#p3"', 'href="chapter1_1.xhtml#p3"', SplitMergeBook::chapter2()), $this->workingFile(SplitMergeBook::CHAPTER_2), 'chapter1.xhtml#p1 and chapter1.xhtml stay');
        $this->assertSame(str_replace(['Text/chapter1.xhtml#p3', 'Text/chapter1.xhtml#pic'], ['Text/chapter1_1.xhtml#p3', 'Text/chapter1_1.xhtml#pic'], SplitMergeBook::nav()), $this->workingFile(SplitMergeBook::NAV), 'the table of contents and the landmarks');
        $this->assertSame(str_replace('Text/chapter1.xhtml#pic', 'Text/chapter1_1.xhtml#pic', SplitMergeBook::ncx()), $this->workingFile(SplitMergeBook::NCX));

        // The package document: the item after the page's, the svg property with the picture, the itemref after the
        // page's, non-linear as it is; the guide's picture in the new page, its start in the first part
        $this->assertSame(str_replace(
            [
                '<item id="ch1" href="Text/chapter1.xhtml" media-type="application/xhtml+xml" properties="svg"/>',
                '<itemref idref="ch1" linear="no"/>',
                'href="Text/chapter1.xhtml#pic"',
            ],
            [
                "<item id=\"ch1\" href=\"Text/chapter1.xhtml\" media-type=\"application/xhtml+xml\"/>\n    <item id=\"chapter1_1.xhtml\" href=\"Text/chapter1_1.xhtml\" media-type=\"application/xhtml+xml\" properties=\"svg\"/>",
                "<itemref idref=\"ch1\" linear=\"no\"/>\n    <itemref idref=\"chapter1_1.xhtml\" linear=\"no\"/>",
                'href="Text/chapter1_1.xhtml#pic"',
            ],
            $opf,
        ), $this->workingFile(SplitMergeBook::OPF_PATH));

        $this->assertSame(['path' => SplitMergeBook::CHAPTER_1, 'new_path' => self::NEW_PAGE, 'files' => $preview['files']], $answer['result']);
        $this->assertSame([self::NEW_PAGE], $answer['added']);
        $this->assertEqualsCanonicalizing([SplitMergeBook::CHAPTER_1, SplitMergeBook::NAV, SplitMergeBook::NCX, SplitMergeBook::CHAPTER_2, SplitMergeBook::OPF_PATH], array_column($answer['changed'], 'path'));
        $this->assertSame(sha1($part1), array_column($answer['changed'], 'etag', 'path')[SplitMergeBook::CHAPTER_1], 'the tab of the page reloads');
        $files = self::filesOf($answer['state']);
        $this->assertTrue($files[self::NEW_PAGE]['added']);
        $this->assertSame($files[SplitMergeBook::CHAPTER_1]['spine_index'] + 1, $files[self::NEW_PAGE]['spine_index']);
        $this->assertContains(self::NEW_PAGE, array_column($this->session->getEntries(), 'name'), 'the session stores the new list');
        $this->assertTrue($this->session->isDirty());
    }

    public function testACursorInsideMarkupMovesToItsStart(): void
    {
        $this->setUpBook(SplitMergeBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        // In a start tag: before it, between the paragraphs of the <div>
        $preview = $service->splitPreview($this->book, SplitMergeBook::CHAPTER_1, ...self::cursor(SplitMergeBook::chapter1(), "paragraphs -->\n<p i"));
        $this->assertSame([13, 1, ['div']], [$preview['line'], $preview['column'], $preview['reopened']]);
        $this->assertSame(4, $preview['moved_ids'], 'p2, em1, p3 and pic');

        // In a comment
        $preview = $service->splitPreview($this->book, SplitMergeBook::CHAPTER_1, ...self::cursor(SplitMergeBook::chapter1(), '<!-- a com'));
        $this->assertSame([12, 1, ['div']], [$preview['line'], $preview['column'], $preview['reopened']]);

        // In a character reference
        [$line, $column] = self::cursor(SplitMergeBook::chapter1(), '</a> &am');
        $preview = $service->splitPreview($this->book, SplitMergeBook::CHAPTER_1, $line, $column);
        $this->assertSame([11, $column - 3, ['div', 'p']], [$preview['line'], $preview['column'], $preview['reopened']]);

        // In the middle of the emoji's two UTF-16 units: before it
        [$line, $column] = self::cursor(SplitMergeBook::chapter1(), 'emphasis 😀');
        $preview = $service->splitPreview($this->book, SplitMergeBook::CHAPTER_1, $line, $column - 1);
        $this->assertSame([$line, $column - 2], [$preview['line'], $preview['column']]);
    }

    public function testASplitBetweenElementsOfTheBodyTakesTheNextFreeName(): void
    {
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, ['OEBPS/Text/chapter2_1.xhtml' => SplitMergeBook::chapter2()]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);

        // At the start of the line of the paragraph
        $answer = $this->splitMerge($editor)->split($this->book, SplitMergeBook::CHAPTER_2, sha1(SplitMergeBook::chapter2()), 10, 1);

        $chapter2 = SplitMergeBook::chapter2();
        $paragraph = strpos($chapter2, '<p>Back');
        $this->assertSame('OEBPS/Text/chapter2_2.xhtml', $answer['result']['new_path'], 'chapter2_1.xhtml is taken');
        $this->assertSame(substr($chapter2, 0, $paragraph - 1) . "\n</body>\n</html>\n", $this->workingFile(SplitMergeBook::CHAPTER_2), 'the white space at the cut dropped');
        $this->assertSame(substr($chapter2, 0, strpos($chapter2, '<body>')) . "<body>\n" . substr($chapter2, $paragraph), $this->workingFile('OEBPS/Text/chapter2_2.xhtml'));
        $opf = $this->workingFile(SplitMergeBook::OPF_PATH);
        $this->assertStringContainsString("<itemref idref=\"ch2\"/>\n    <itemref idref=\"chapter2_2.xhtml\"/>\n", $opf, 'linear, as the page');
        $this->assertStringContainsString('<item id="chapter2_2.xhtml" href="Text/chapter2_2.xhtml" media-type="application/xhtml+xml"/>', $opf);
        $this->assertSame(SplitMergeBook::nav(), $this->workingFile(SplitMergeBook::NAV), 'a link without a fragment stays on the first part');
    }

    public function testEachPartKeepsTheScriptedPropertyItNeeds(): void
    {
        $opf = str_replace('<item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml"/>', '<item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml" properties="scripted"/>', SplitMergeBook::opf());
        $script = '<script type="text/javascript" src="../Misc/a.js"></script>';
        $cases = [
            // In the body before the cut: the first part only
            'a script in the first part' => [str_replace('<h1 id="c2">', $script . "\n<h1 id=\"c2\">", SplitMergeBook::chapter2()), true, false],
            // In the head, which the new page copies: both
            'a script in the head' => [str_replace('</head>', "  {$script}\n</head>", SplitMergeBook::chapter2()), true, true],
            // Scripted for an onclick, without a <script>: no hint of where it is needed, both
            'no script element' => [str_replace('<h1 id="c2">', '<h1 id="c2" onclick="go()">', SplitMergeBook::chapter2()), true, true],
        ];
        foreach ($cases as $case => [$chapter2, $page, $newPage]) {
            $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [SplitMergeBook::CHAPTER_2 => $chapter2], $opf));
            $editor = $this->editor();
            $editor->open($this->book, $this->user);
            // After the heading
            [$line, $column] = self::cursor($chapter2, '</h1>');

            $this->splitMerge($editor)->split($this->book, SplitMergeBook::CHAPTER_2, sha1($chapter2), $line, $column);

            $written = $this->workingFile(SplitMergeBook::OPF_PATH);
            $this->assertStringContainsString('<item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml"' . ($page ? ' properties="scripted"' : '') . '/>', $written, $case);
            $this->assertStringContainsString('<item id="chapter2_1.xhtml" href="Text/chapter2_1.xhtml" media-type="application/xhtml+xml"' . ($newPage ? ' properties="scripted"' : '') . '/>', $written, $case);
            $this->fixture->cleanup();
            $this->session = null;
        }
    }

    public function testWhatRefusesASplit(): void
    {
        $latin1 = str_replace('Two</h1>', "Tw\xE9</h1>", SplitMergeBook::chapter2());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [SplitMergeBook::CHAPTER_3 => $latin1]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);
        $chapter2 = SplitMergeBook::chapter2();

        $refused = [
            'in the head' => [SplitMergeBook::CHAPTER_2, 5, 3, 'body of the page'],
            'nothing before' => [SplitMergeBook::CHAPTER_2, 9, 1, 'Nothing is before'],
            'nothing after' => [SplitMergeBook::CHAPTER_2, ...self::cursor($chapter2, 'on</a>.</p>'), 'Nothing is after'],
            'a line the page does not have' => [SplitMergeBook::CHAPTER_2, 40, 1, 'no line 40'],
            'a column past the line' => [SplitMergeBook::CHAPTER_2, 9, 40, 'no column 40'],
            'the nav' => [SplitMergeBook::NAV, 5, 1, 'navigation document'],
            'a style sheet' => [SplitMergeBook::STYLE, 1, 1, 'not an XHTML page'],
        ];
        foreach ($refused as $case => [$path, $line, $column, $message]) {
            try {
                $service->splitPreview($this->book, $path, $line, $column);
                $this->fail(sprintf('%s: not refused.', $case));
            } catch (EditorException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $case);
            }
        }

        try {
            $service->split($this->book, SplitMergeBook::CHAPTER_3, sha1($latin1), 10, 1);
            $this->fail('A page that is not UTF-8 was split.');
        } catch (EditorFilesNotWellFormedException $e) {
            $this->assertSame([['path' => SplitMergeBook::CHAPTER_3, 'line' => null, 'message' => 'Not UTF-8.']], $e->getFiles());
        }

        try {
            $service->split($this->book, SplitMergeBook::CHAPTER_2, sha1('another version'), 10, 1);
            $this->fail('A page changed since the preview was split.');
        } catch (EditorConflictException $e) {
            $this->assertSame(EditorConflictException::REASON_ETAG, $e->getReason());
        }

        $broken = str_replace('Two</h1>', 'Two', $chapter2);
        $editor->writeFile($this->book, SplitMergeBook::CHAPTER_2, $broken, sha1($chapter2));
        try {
            $service->splitPreview($this->book, SplitMergeBook::CHAPTER_2, 10, 1);
            $this->fail('A page that is not well-formed was cut.');
        } catch (EditorFilesNotWellFormedException $e) {
            $this->assertSame(SplitMergeBook::CHAPTER_2, $e->getFiles()[0]['path']);
            $this->assertIsInt($e->getFiles()[0]['line']);
        }

        $this->assertSame(SplitMergeBook::opf(), $this->workingFile(SplitMergeBook::OPF_PATH));
        $this->assertCount(count(SplitMergeBook::entries()) + 3, $this->session->getEntries(), 'no file added');
    }

    public function testAFileThatNamesThePageMustBeWellFormed(): void
    {
        $this->setUpBook(SplitMergeBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        // Chapter 2 links to chapter 1: a broken tag could hide such a link
        $broken = str_replace('Two</h1>', 'Two', SplitMergeBook::chapter2());
        $editor->writeFile($this->book, SplitMergeBook::CHAPTER_2, $broken, sha1(SplitMergeBook::chapter2()));
        $service = $this->splitMerge($editor);
        [$line, $column] = self::cursor(SplitMergeBook::chapter1(), 'emphasis 😀');

        $preview = $service->splitPreview($this->book, SplitMergeBook::CHAPTER_1, $line, $column);
        $this->assertSame([SplitMergeBook::CHAPTER_2], array_column($preview['not_well_formed'], 'path'));

        $this->expectException(EditorFilesNotWellFormedException::class);
        try {
            $service->split($this->book, SplitMergeBook::CHAPTER_1, $preview['etag'], $line, $column);
        } finally {
            $this->assertSame(SplitMergeBook::chapter1(), $this->workingFile(SplitMergeBook::CHAPTER_1));
            $this->assertFileDoesNotExist($this->workspace->getContentDir(self::BOOK_ID) . '/' . self::NEW_PAGE);
        }
    }

    public function testMergingAPageOfAnotherFolder(): void
    {
        $this->setUpBook(SplitMergeBook::create(...));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        // In any order: the spine's decides
        $preview = $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_3, SplitMergeBook::CHAPTER_2]);

        $this->assertSame(SplitMergeBook::CHAPTER_2, $preview['path']);
        $this->assertSame([
            ['path' => SplitMergeBook::CHAPTER_2, 'etag' => sha1(SplitMergeBook::chapter2()), 'part_id' => null, 'id_added' => false],
            ['path' => SplitMergeBook::CHAPTER_3, 'etag' => sha1(SplitMergeBook::chapter3()), 'part_id' => 'section-1', 'id_added' => true],
        ], $preview['pages']);
        $this->assertSame([
            ['path' => SplitMergeBook::CHAPTER_3, 'message' => 'Its style sheets (other.css) are not those of "chapter2.xhtml" (style.css), which will style its text.'],
            ['path' => SplitMergeBook::CHAPTER_3, 'message' => 'Its <style> block(s) are dropped with its <head>; "chapter2.xhtml" does not have them.'],
            ['path' => SplitMergeBook::CHAPTER_3, 'message' => 'The attributes of its <body> are lost: class="part" epub:type="bodymatter".'],
        ], $preview['warnings']);
        $this->assertSame([], $preview['duplicate_ids']);
        $this->assertSame([], $preview['notes'], 'the first page declares epub: too');
        $this->assertEqualsCanonicalizing([
            ['path' => SplitMergeBook::NAV, 'references' => 2],
            ['path' => SplitMergeBook::NCX, 'references' => 1],
            ['path' => SplitMergeBook::CHAPTER_1, 'references' => 2],
            ['path' => SplitMergeBook::OPF_PATH, 'references' => 1],
        ], $preview['files'], 'the table of contents and the landmark, the guide; not the pages themselves');
        $this->assertSame(SplitMergeBook::chapter2(), $this->workingFile(SplitMergeBook::CHAPTER_2));

        $answer = $service->merge($this->book, array_map(static fn (array $page): array => ['path' => $page['path'], 'etag' => $page['etag']], array_reverse($preview['pages'])));

        // The body of chapter 3 before </body>: its id on its first element, its links from the folder of chapter 2
        // (the image), to a merged page (itself, by name), to chapter 2 itself, and to its own <body>, which went
        $this->assertSame(str_replace(
            "<a href=\"Part/chapter3.xhtml\">on</a>.</p>\n</body>",
            "<a href=\"chapter2.xhtml#section-1\">on</a>.</p>\n"
            . "<p id=\"section-1\">Three, see <a href=\"chapter2.xhtml#c2\">two</a> and <span id=\"n3\" epub:type=\"keyword\">this</span> <img src=\"../Images/a.png\" alt=\"\"/>.</p>\n"
            . "  <p>More <a href=\"chapter2.xhtml#n3\">here</a>, <a href=\"#n3\">there</a>, <a href=\"#section-1\">top</a>.</p>\n</body>",
            SplitMergeBook::chapter2(),
        ), $this->workingFile(SplitMergeBook::CHAPTER_2));
        // A fragment kept; the id of the <body> that went is the part's
        $this->assertSame(str_replace(['href="Part/chapter3.xhtml#n3"', 'href="Part/chapter3.xhtml#b3"'], ['href="chapter2.xhtml#n3"', 'href="chapter2.xhtml#section-1"'], SplitMergeBook::chapter1()), $this->workingFile(SplitMergeBook::CHAPTER_1));
        $this->assertSame(
            str_replace('Text/Part/chapter3.xhtml"', 'Text/chapter2.xhtml#section-1"', SplitMergeBook::nav()),
            $this->workingFile(SplitMergeBook::NAV),
            'the table of contents and the landmark follow',
        );
        $this->assertSame(str_replace('Text/Part/chapter3.xhtml#n3', 'Text/chapter2.xhtml#n3', SplitMergeBook::ncx()), $this->workingFile(SplitMergeBook::NCX));
        $this->assertSame(str_replace(
            [
                '<item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml"/>',
                "\n    <item id=\"ch3\" href=\"Text/Part/chapter3.xhtml\" media-type=\"application/xhtml+xml\" properties=\"scripted\"/>",
                "\n    <itemref idref=\"ch3\"/>",
                'href="Text/Part/chapter3.xhtml"',
            ],
            ['<item id="ch2" href="Text/chapter2.xhtml" media-type="application/xhtml+xml" properties="scripted"/>', '', '', 'href="Text/chapter2.xhtml#section-1"'],
            SplitMergeBook::opf(),
        ), $this->workingFile(SplitMergeBook::OPF_PATH), 'manifest and spine as a delete leaves them; the guide follows; the property passed on');

        $this->assertSame(['path' => SplitMergeBook::CHAPTER_2, 'merged' => [SplitMergeBook::CHAPTER_3], 'files' => $preview['files'], 'warnings' => []], $answer['result']);
        $this->assertSame([SplitMergeBook::CHAPTER_3], $answer['deleted']);
        $this->assertEqualsCanonicalizing([SplitMergeBook::CHAPTER_2, SplitMergeBook::CHAPTER_1, SplitMergeBook::NAV, SplitMergeBook::NCX, SplitMergeBook::OPF_PATH], array_column($answer['changed'], 'path'));
        $this->assertArrayNotHasKey(SplitMergeBook::CHAPTER_3, self::filesOf($answer['state']));
        $this->assertSame([SplitMergeBook::CHAPTER_3], $this->session->getRemoved());
        $this->assertFileDoesNotExist($this->workspace->getContentDir(self::BOOK_ID) . '/' . SplitMergeBook::CHAPTER_3);
    }

    public function testAMergeKeepsTheIdOfTheFirstElementAndTakesTheLineBreaksOfTheFirstPage(): void
    {
        // Two guide references and two landmarks that say the same once chapter 2 is a part of chapter 1
        $opf = str_replace('</guide>', "  <reference type=\"toc\" title=\"Two\" href=\"Text/chapter2.xhtml\"/>\n    <reference type=\"toc\" title=\"Two, again\" href=\"Text/chapter2.xhtml#c2\"/>\n  </guide>", SplitMergeBook::opf());
        $nav = str_replace('</ol></nav>
</body>', "  <li><a epub:type=\"toc\" href=\"Text/chapter2.xhtml\">Two</a></li>\n  <li><a epub:type=\"toc\" href=\"Text/chapter2.xhtml#c2\">Two, again</a></li>\n</ol></nav>\n</body>", SplitMergeBook::nav());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [SplitMergeBook::NAV => $nav], $opf));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        $preview = $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_1, SplitMergeBook::CHAPTER_2]);
        $this->assertSame([null, 'c2'], array_column($preview['pages'], 'part_id'));
        $this->assertSame([false, false], array_column($preview['pages'], 'id_added'));
        $this->assertSame([], $preview['warnings'], 'the same style sheet, no <body> attribute');

        $service->merge($this->book, array_map(static fn (array $page): array => ['path' => $page['path'], 'etag' => $page['etag']], $preview['pages']));

        $chapter1 = SplitMergeBook::chapter1();
        $expected = str_replace(
            ["href=\"chapter2.xhtml#c2\"", "</svg>\r\n</div>\r\n</body>"],
            ["href=\"chapter1.xhtml#c2\"", "</svg>\r\n</div>\r\n<h1 id=\"c2\">Two</h1>\r\n<p>Back to <a href=\"chapter1.xhtml#p3\">three</a>, <a href=\"chapter1.xhtml#p1\">one</a>, <a href=\"chapter1.xhtml\">the start</a>, <a href=\"Part/chapter3.xhtml\">on</a>.</p>\r\n</body>"],
            $chapter1,
        );
        $this->assertSame($expected, $this->workingFile(SplitMergeBook::CHAPTER_1), 'Windows line breaks in the part too; a link to the first page stays');
        $this->assertStringContainsString('<li><a href="Text/chapter1.xhtml#c2">Two</a></li>', $this->workingFile(SplitMergeBook::NAV));
        $this->assertStringContainsString('<a href="../chapter1.xhtml#c2">two</a>', $this->workingFile(SplitMergeBook::CHAPTER_3));
        // The second of each pair said the same as the first: it went
        $this->assertStringContainsString("<li><a epub:type=\"toc\" href=\"Text/chapter1.xhtml#c2\">Two</a></li>\n</ol></nav>", $this->workingFile(SplitMergeBook::NAV));
        $this->assertStringContainsString("<reference type=\"toc\" title=\"Two\" href=\"Text/chapter1.xhtml#c2\"/>\n  </guide>", $this->workingFile(SplitMergeBook::OPF_PATH));
    }

    public function testAPrefixThePartsUseIsDeclaredOnTheFirstPage(): void
    {
        $chapter2 = str_replace(' xmlns:epub="http://www.idpf.org/2007/ops"', '', SplitMergeBook::chapter2());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [SplitMergeBook::CHAPTER_2 => $chapter2]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        $preview = $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_2, SplitMergeBook::CHAPTER_3]);
        $this->assertSame([['path' => SplitMergeBook::CHAPTER_3, 'message' => 'Its prefix "epub" (http://www.idpf.org/2007/ops) is declared on the <html> of "chapter2.xhtml" too, for the elements and attributes that use it.']], $preview['notes']);

        $service->merge($this->book, array_map(static fn (array $page): array => ['path' => $page['path'], 'etag' => $page['etag']], $preview['pages']));
        $this->assertStringContainsString('<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="en" xmlns:epub="http://www.idpf.org/2007/ops">', $this->workingFile(SplitMergeBook::CHAPTER_2));
        $this->assertTrue((new XmlWellFormednessChecker())->check($this->workingFile(SplitMergeBook::CHAPTER_2))['well_formed']);
    }

    public function testAPrefixBoundToAnotherNamespaceOrAnEntityTheFirstPageCannotUseRefusesTheMerge(): void
    {
        $xhtml11 = '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">';
        $chapter1 = str_replace('<!DOCTYPE html>', $xhtml11, SplitMergeBook::chapter1());
        $chapter3 = str_replace(['<!DOCTYPE html>', 'Three, see'], [$xhtml11, 'Three,&nbsp;see'], SplitMergeBook::chapter3());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [
            SplitMergeBook::CHAPTER_1 => $chapter1,
            SplitMergeBook::CHAPTER_2 => str_replace('xmlns:epub="http://www.idpf.org/2007/ops"', 'xmlns:epub="urn:another"', SplitMergeBook::chapter2()),
        ]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        try {
            $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_2, SplitMergeBook::CHAPTER_3]);
            $this->fail('A prefix bound to two namespaces was merged.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('binds the prefix "epub" to http://www.idpf.org/2007/ops, "chapter2.xhtml" to urn:another', $e->getMessage());
        }
        $this->fixture->cleanup();
        $this->session = null;

        // <!DOCTYPE html> knows no &nbsp;
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [SplitMergeBook::CHAPTER_1 => $chapter1, SplitMergeBook::CHAPTER_3 => $chapter3]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);
        try {
            $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_2, SplitMergeBook::CHAPTER_3]);
            $this->fail('An entity the first page cannot use was merged.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('"OEBPS/Text/Part/chapter3.xhtml" uses the entity &nbsp; (line 10), which "chapter2.xhtml" cannot use', $e->getMessage());
        }

        // Under an XHTML DOCTYPE, XHTML's entities come along
        $preview = $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_1, SplitMergeBook::CHAPTER_3]);
        $service->merge($this->book, array_map(static fn (array $page): array => ['path' => $page['path'], 'etag' => $page['etag']], $preview['pages']));
        $this->assertStringContainsString('Three,&nbsp;see', $this->workingFile(SplitMergeBook::CHAPTER_1));
    }

    public function testThePackageDocumentIsLoadedBeforeAnythingIsWritten(): void
    {
        // A package document in ISO-8859-1: it parses, but the editor changes UTF-8 files only
        $opf = str_replace(['encoding="UTF-8"', 'Split and merge'], ['encoding="ISO-8859-1"', "Split and merg\xE9"], SplitMergeBook::opf());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [], $opf));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);
        [$line, $column] = self::cursor(SplitMergeBook::chapter1(), 'emphasis 😀');

        foreach ([
            'split' => fn () => $service->split($this->book, SplitMergeBook::CHAPTER_1, sha1(SplitMergeBook::chapter1()), $line, $column),
            'merge' => fn () => $service->merge($this->book, [['path' => SplitMergeBook::CHAPTER_2, 'etag' => sha1(SplitMergeBook::chapter2())], ['path' => SplitMergeBook::CHAPTER_3, 'etag' => sha1(SplitMergeBook::chapter3())]]),
        ] as $operation => $change) {
            try {
                $change();
                $this->fail(sprintf('The %s changed a package document it cannot write.', $operation));
            } catch (EditorException $e) {
                $this->assertStringContainsString('is not UTF-8', $e->getMessage(), $operation);
            }
            $this->assertSame(SplitMergeBook::chapter1(), $this->workingFile(SplitMergeBook::CHAPTER_1), $operation);
            $this->assertSame(SplitMergeBook::chapter2(), $this->workingFile(SplitMergeBook::CHAPTER_2), $operation);
            $this->assertSame(SplitMergeBook::nav(), $this->workingFile(SplitMergeBook::NAV), $operation);
            $this->assertSame(SplitMergeBook::ncx(), $this->workingFile(SplitMergeBook::NCX), $operation);
            $this->assertFileDoesNotExist($this->workspace->getContentDir(self::BOOK_ID) . '/' . self::NEW_PAGE, $operation);
            $this->assertFileExists($this->workspace->getContentDir(self::BOOK_ID) . '/' . SplitMergeBook::CHAPTER_3, $operation);
        }
        $this->assertFalse($this->session->isDirty());
    }

    public function testAnIdInMoreThanOnePageRefusesTheMerge(): void
    {
        $chapter3 = str_replace('<span id="n3"', '<span id="p1"', SplitMergeBook::chapter3());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, [SplitMergeBook::CHAPTER_3 => $chapter3]));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        $preview = $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_1, SplitMergeBook::CHAPTER_2, SplitMergeBook::CHAPTER_3]);
        $this->assertSame([
            ['id' => 'p1', 'path' => SplitMergeBook::CHAPTER_1, 'line' => 11],
            ['id' => 'p1', 'path' => SplitMergeBook::CHAPTER_3, 'line' => 10],
        ], $preview['duplicate_ids']);
        $this->assertSame([null, 'c2', 'section-1'], array_column($preview['pages'], 'part_id'));

        try {
            $service->merge($this->book, array_map(static fn (array $page): array => ['path' => $page['path'], 'etag' => $page['etag']], $preview['pages']));
            $this->fail('Pages with the same id were merged.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('1 id(s) are in more than one of the pages', $e->getMessage());
            $this->assertStringContainsString('(p1)', $e->getMessage());
        }
        $this->assertSame(SplitMergeBook::chapter1(), $this->workingFile(SplitMergeBook::CHAPTER_1));
        $this->assertSame(SplitMergeBook::opf(), $this->workingFile(SplitMergeBook::OPF_PATH));
        $this->assertFalse($this->session->isDirty());
    }

    public function testWhatRefusesAMerge(): void
    {
        // Chapter 3 out of the spine; a page whose body has only text
        $opf = str_replace(
            ["\n    <itemref idref=\"ch3\"/>", '<item id="img"'],
            ['', '<item id="txt" href="Text/text.xhtml" media-type="application/xhtml+xml"/><item id="img"'],
            SplitMergeBook::opf(),
        );
        $opf = str_replace('<itemref idref="ch2"/>', '<itemref idref="ch2"/><itemref idref="txt"/>', $opf);
        $text = str_replace(['<h1 id="c2">Two</h1>', "<p>Back to <a href=\"chapter1.xhtml#p3\">three</a>, <a href=\"chapter1.xhtml#p1\">one</a>, <a href=\"chapter1.xhtml\">the start</a>, <a href=\"Part/chapter3.xhtml\">on</a>.</p>\n"], ['Only text', ''], SplitMergeBook::chapter2());
        $this->setUpBook(static fn (EpubFixture $fixture): string => SplitMergeBook::create($fixture, ['OEBPS/Text/text.xhtml' => $text], $opf));
        $editor = $this->editor();
        $editor->open($this->book, $this->user);
        $service = $this->splitMerge($editor);

        $refused = [
            'one page' => [[SplitMergeBook::CHAPTER_1], 'at least two'],
            'the same page twice' => [[SplitMergeBook::CHAPTER_1, SplitMergeBook::CHAPTER_1], 'given twice'],
            'the nav' => [[SplitMergeBook::CHAPTER_1, SplitMergeBook::NAV], 'navigation document'],
            'a page out of the spine' => [[SplitMergeBook::CHAPTER_2, SplitMergeBook::CHAPTER_3], 'not in the spine'],
            'a body without an element' => [[SplitMergeBook::CHAPTER_2, 'OEBPS/Text/text.xhtml'], 'has no element'],
            'a style sheet' => [[SplitMergeBook::CHAPTER_2, SplitMergeBook::STYLE], 'not an XHTML page'],
        ];
        foreach ($refused as $case => [$paths, $message]) {
            try {
                $service->mergePreview($this->book, $paths);
                $this->fail(sprintf('%s: not refused.', $case));
            } catch (EditorException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $case);
            }
        }

        try {
            $service->merge($this->book, [['path' => SplitMergeBook::CHAPTER_1, 'etag' => sha1(SplitMergeBook::chapter1())], ['path' => SplitMergeBook::CHAPTER_2, 'etag' => sha1('older')]]);
            $this->fail('A page changed since the preview was merged.');
        } catch (EditorConflictException $e) {
            $this->assertSame(EditorConflictException::REASON_ETAG, $e->getReason());
            $this->assertStringContainsString(SplitMergeBook::CHAPTER_2, $e->getMessage());
        }

        $broken = str_replace('Two</h1>', 'Two', SplitMergeBook::chapter2());
        $editor->writeFile($this->book, SplitMergeBook::CHAPTER_2, $broken, sha1(SplitMergeBook::chapter2()));
        try {
            $service->mergePreview($this->book, [SplitMergeBook::CHAPTER_1, SplitMergeBook::CHAPTER_2]);
            $this->fail('A page that is not well-formed was merged.');
        } catch (EditorFilesNotWellFormedException $e) {
            $this->assertSame([SplitMergeBook::CHAPTER_2], array_column($e->getFiles(), 'path'));
        }
        $this->assertSame(SplitMergeBook::chapter1(), $this->workingFile(SplitMergeBook::CHAPTER_1));
    }

    public function testTheCursorAsAByteOffsetAndBack(): void
    {
        // Byte order mark, then "\r\n", a lone "\r" and "\n" line breaks, and a character outside the BMP
        $bytes = "\u{FEFF}ab\r\ncd\ref\ng😀h";

        $this->assertSame(3, BookSplitMerge::byteOffset($bytes, 1, 1), 'after the byte order mark');
        $this->assertSame(5, BookSplitMerge::byteOffset($bytes, 1, 3), 'the end of the line');
        $this->assertSame(7, BookSplitMerge::byteOffset($bytes, 2, 1));
        $this->assertSame(10, BookSplitMerge::byteOffset($bytes, 3, 1), 'after a lone "\r"');
        $this->assertSame(13, BookSplitMerge::byteOffset($bytes, 4, 1));
        $this->assertSame(14, BookSplitMerge::byteOffset($bytes, 4, 2));
        $this->assertSame(14, BookSplitMerge::byteOffset($bytes, 4, 3), 'between the two units of the emoji: before it');
        $this->assertSame(18, BookSplitMerge::byteOffset($bytes, 4, 4), 'the emoji counts two units');
        $this->assertSame(19, BookSplitMerge::byteOffset($bytes, 4, 5));
        $this->assertSame([4, 4], BookSplitMerge::position($bytes, 18));
        $this->assertSame([2, 1], BookSplitMerge::position($bytes, 7));
        $this->assertSame([1, 1], BookSplitMerge::position($bytes, 3));

        foreach ([[4, 6, 'no column 6'], [1, 4, 'no column 4'], [5, 1, 'no line 5']] as [$line, $column, $message]) {
            try {
                BookSplitMerge::byteOffset($bytes, $line, $column);
                $this->fail(sprintf('%d:%d is in the file.', $line, $column));
            } catch (EditorException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    private function splitMerge(BookEditor $editor): BookSplitMerge
    {
        $references = new EpubReferences(new XmlWellFormednessChecker());

        return new BookSplitMerge($editor, new BookFileOperations($editor, $this->workspace, $references), $references, $this->workspace);
    }

    /**
     * The editor's line and column (from 1, the column in UTF-16 units) right after the first $before in the text of
     * a file.
     *
     * @return array{int, int}
     */
    private static function cursor(string $bytes, string $before): array
    {
        $text = (string) EpubText::decode($bytes)?->text;
        $at = strpos($text, $before);
        self::assertNotFalse($at, $before);
        $lines = explode("\n", substr($text, 0, $at + strlen($before)));

        return [count($lines), intdiv(strlen((string) mb_convert_encoding((string) end($lines), 'UTF-16LE', 'UTF-8')), 2) + 1];
    }
}
