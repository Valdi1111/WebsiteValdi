<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Api\EditorTocInput;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\EpubTocEditor;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The table of contents on real working copies (TocBooks: EPUB 3 with nav and NCX, EPUB 2 with an NCX only):
 * - read from the nav (its first list, also inside a wrapper; or the NCX), the targets resolved against each file, an
 *   entry without a link and a title with markup (which a write makes plain text) reported;
 * - generated from the headings of the spine's pages in spine order: the nav and the pages that are not well-formed
 *   left out, the text of the headings as a reader shows it, ids proposed that no element of the page has;
 * - written into the nav (its list only: heading, landmarks kept) and the NCX (navPoints, playOrder, ids that the page
 *   list does not use, dtb:depth), with the ids added to the headings by an edit of their start tag only (byte order
 *   mark, Windows line breaks, &nbsp; kept);
 * - refused before anything is written: an old etag, a heading that changed, a depth that jumps, a book with neither
 *   nav nor NCX.
 */
class EpubTocEditorTest extends TestCase
{
    private EpubFixture $fixture;
    private EpubTocEditor $editor;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->editor = new EpubTocEditor();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testTheTableOfContentsIsReadFromTheNav(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);

        $toc = $this->editor->read($copy, $package);

        $this->assertSame('nav', $toc['source']);
        $this->assertSame(['path' => TocBooks::NAV, 'error' => null], $toc['nav']);
        $this->assertSame(['path' => TocBooks::NCX, 'error' => null], $toc['ncx']);
        $this->assertSame([
            ['title' => 'Chapter One', 'path' => TocBooks::CHAPTER_1, 'fragment' => null, 'depth' => 1],
            ['title' => 'A Section', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'sec', 'depth' => 2],
            ['title' => 'Chapter Two', 'path' => TocBooks::CHAPTER_2, 'fragment' => null, 'depth' => 1],
            ['title' => 'No link', 'path' => null, 'fragment' => null, 'depth' => 1],
        ], self::entries($toc));
        $this->assertCount(1, $toc['warnings']);
        $this->assertStringContainsString('1 entry has no target', $toc['warnings'][0]);
    }

    public function testAnEpub2TableOfContentsIsReadFromTheNcx(): void
    {
        [$copy, $package] = TocBooks::openEpub2($this->fixture);

        $toc = $this->editor->read($copy, $package);

        $this->assertSame('ncx', $toc['source']);
        $this->assertNull($toc['nav']);
        $this->assertSame([
            ['title' => 'Chapter One', 'path' => TocBooks::CHAPTER_1, 'fragment' => null, 'depth' => 1],
            ['title' => 'A Section', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'sec', 'depth' => 2],
        ], self::entries($toc));
        $this->assertSame([], $toc['warnings']);
    }

    public function testANavThatCannotBeReadFallsBackToTheNcx(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture, replace: [TocBooks::NAV => '<html xmlns="http://www.w3.org/1999/xhtml"><body><p>No toc&nbsp;here</p></body></html>']);

        $toc = $this->editor->read($copy, $package);

        $this->assertSame('ncx', $toc['source']);
        $this->assertNotNull($toc['nav']['error']);
        $this->assertCount(2, $toc['entries']);
    }

    public function testAListInsideAWrapperIsReadAndReplacedWhereItIs(): void
    {
        $nav = str_replace(
            ['<h1>Contents</h1>', "      </ol>\n    </nav>\n    <nav epub:type=\"landmarks\""],
            ['<h1>Contents</h1><div class="toc">', "      </ol></div>\n    </nav>\n    <nav epub:type=\"landmarks\""],
            TocBooks::nav(),
        );
        [$copy, $package] = TocBooks::openEpub3($this->fixture, replace: [TocBooks::NAV => $nav]);
        $toc = $this->editor->read($copy, $package);
        $this->assertSame('nav', $toc['source']);
        $this->assertSame(['Chapter One', 'A Section', 'Chapter Two', 'No link'], array_column($toc['entries'], 'title'));

        $this->editor->write($copy, $package, new EditorTocInput($toc['etag'], [['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'depth' => 1]]));

        $written = file_get_contents($copy->pathOf(TocBooks::NAV));
        // One list in the toc nav, in its wrapper (the landmarks have the other one)
        $this->assertSame(2, substr_count($written, '<ol>'));
        $this->assertStringContainsString("<h1>Contents</h1><div class=\"toc\">\n      <ol>\n        <li><a href=\"chapter1.xhtml\">One</a></li>\n      </ol></div>\n    </nav>", $written);
        $this->assertSame(['One'], array_column($this->editor->read($copy, $package)['entries'], 'title'));
    }

    public function testTitlesWithMarkupAreReportedBeforeAWriteMakesThemPlainText(): void
    {
        $nav = str_replace('<a href="chapter1.xhtml#sec">A Section</a>', '<a href="chapter1.xhtml#sec">A <ruby>Section<rt>sekushon</rt></ruby></a>', TocBooks::nav());
        [$copy, $package] = TocBooks::openEpub3($this->fixture, replace: [TocBooks::NAV => $nav]);

        $toc = $this->editor->read($copy, $package);

        $this->assertSame('A Section', $toc['entries'][1]['title']);
        $this->assertCount(2, $toc['warnings']);
        $this->assertStringContainsString('1 entry has markup in its title', $toc['warnings'][1]);
    }

    public function testTheHeadingsOfTheSpineAreProposedInSpineOrder(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);

        $proposal = $this->editor->generate($copy, $package);

        $this->assertSame([
            [TocBooks::CHAPTER_1, 0, 1, 'Chapter One', null, 'toc-2', 8, false],
            [TocBooks::CHAPTER_1, 1, 2, 'A Section', 'sec', null, 10, false],
            [TocBooks::CHAPTER_1, 2, 2, 'Second Part', null, 'toc-3', 11, false],
            [TocBooks::CHAPTER_1, 3, 3, 'Ornament', null, 'toc-4', 12, true],
            [TocBooks::CHAPTER_2, 0, 1, 'Chapter Two: Café', null, 'toc-1', 6, false],
            [TocBooks::CHAPTER_2, 1, 3, 'Deep', null, 'toc-2', 7, false],
        ], array_map(static fn (array $heading): array => array_values($heading), $proposal['headings']));
        $this->assertCount(1, $proposal['skipped']);
        $this->assertSame(TocBooks::BROKEN, $proposal['skipped'][0]['path']);
        $this->assertStringContainsString('not well-formed', $proposal['skipped'][0]['reason']);
        $this->assertSame([], $copy->getWrittenNames());
    }

    public function testTheProposalIsWrittenIntoNavNcxAndHeadingsKeepingEverythingElse(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);
        $toc = $this->editor->read($copy, $package);

        $result = $this->editor->write($copy, $package, new EditorTocInput($toc['etag'], self::fromProposal($this->editor->generate($copy, $package))));

        $this->assertSame([TocBooks::CHAPTER_1, TocBooks::CHAPTER_2, TocBooks::NAV, TocBooks::NCX], $copy->getWrittenNames());
        // The pages: the ids inserted in the start tags, every other byte as it was
        $this->assertSame(str_replace(
            ['<h1 class="chapter">', "<h2 title='x'>"],
            ['<h1 id="toc-2" class="chapter">', "<h2 id=\"toc-3\" title='x'>"],
            TocBooks::chapter1(),
        ), file_get_contents($copy->pathOf(TocBooks::CHAPTER_1)));
        $this->assertSame(str_replace(['<h1>', '<h3>'], ['<h1 id="toc-1">', '<h3 id="toc-2">'], TocBooks::chapter2()), file_get_contents($copy->pathOf(TocBooks::CHAPTER_2)));
        // The nav: its list only
        $this->assertSame(str_replace(
            substr(TocBooks::nav(), strpos(TocBooks::nav(), '      <ol>'), strpos(TocBooks::nav(), "    </nav>\n") - strpos(TocBooks::nav(), '      <ol>')),
            <<<XML
                  <ol>
                    <li><a href="chapter1.xhtml#toc-2">Chapter One</a>
                      <ol>
                        <li><a href="chapter1.xhtml#sec">A Section</a></li>
                        <li><a href="chapter1.xhtml#toc-3">Second Part</a></li>
                      </ol>
                    </li>
                    <li><a href="Chapter%202.xhtml#toc-1">Chapter Two: Café</a>
                      <ol>
                        <li><a href="Chapter%202.xhtml#toc-2">Deep</a></li>
                      </ol>
                    </li>
                  </ol>

            XML,
            TocBooks::nav(),
        ), file_get_contents($copy->pathOf(TocBooks::NAV)));
        // The NCX: the navPoints (an id the page list uses is not taken again), the depth; the page list as it was
        $ncx = file_get_contents($copy->pathOf(TocBooks::NCX));
        $this->assertStringContainsString(<<<XML
              <navMap>
                <navPoint id="navPoint-1" playOrder="1">
                  <navLabel>
                    <text>Chapter One</text>
                  </navLabel>
                  <content src="Text/chapter1.xhtml#toc-2"/>
                  <navPoint id="navPoint-2" playOrder="2">
                    <navLabel>
                      <text>A Section</text>
                    </navLabel>
                    <content src="Text/chapter1.xhtml#sec"/>
                  </navPoint>
                  <navPoint id="navPoint-3-2" playOrder="3">
                    <navLabel>
                      <text>Second Part</text>
                    </navLabel>
                    <content src="Text/chapter1.xhtml#toc-3"/>
                  </navPoint>
                </navPoint>
                <navPoint id="navPoint-4" playOrder="4">
                  <navLabel>
                    <text>Chapter Two: Café</text>
                  </navLabel>
                  <content src="Text/Chapter%202.xhtml#toc-1"/>
                  <navPoint id="navPoint-5" playOrder="5">
                    <navLabel>
                      <text>Deep</text>
                    </navLabel>
                    <content src="Text/Chapter%202.xhtml#toc-2"/>
                  </navPoint>
                </navPoint>
              </navMap>
              <pageList>
                <pageTarget id="navPoint-3" type="normal" value="1" playOrder="3">
            XML, $ncx);
        $this->assertStringContainsString('<meta name="dtb:depth" content="2"/>', $ncx);

        $this->assertSame([
            ['path' => TocBooks::CHAPTER_1, 'id' => 'toc-2'],
            ['path' => TocBooks::CHAPTER_1, 'id' => 'toc-3'],
            ['path' => TocBooks::CHAPTER_2, 'id' => 'toc-1'],
            ['path' => TocBooks::CHAPTER_2, 'id' => 'toc-2'],
        ], $result['ids_added']);
        $this->assertSame([], $result['warnings']);
        $this->assertSame('Deep', $result['toc']['entries'][4]['title']);
        $this->assertNotSame($toc['etag'], $result['toc']['etag']);
    }

    public function testWritingTheSameEntriesAgainChangesNothingInThePages(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);
        $entries = self::fromProposal($this->editor->generate($copy, $package));
        $first = $this->editor->write($copy, $package, new EditorTocInput($this->editor->read($copy, $package)['etag'], $entries));
        $pages = [file_get_contents($copy->pathOf(TocBooks::CHAPTER_1)), file_get_contents($copy->pathOf(TocBooks::NAV))];

        // The headings have their ids now: the same entries again add none, and the nav comes out the same
        $second = $this->editor->write($copy, $package, new EditorTocInput($first['toc']['etag'], $entries));

        $this->assertSame([], $second['ids_added']);
        $this->assertSame($pages, [file_get_contents($copy->pathOf(TocBooks::CHAPTER_1)), file_get_contents($copy->pathOf(TocBooks::NAV))]);
    }

    public function testAnEpub2GetsItsNcxWrittenAndItsDepth(): void
    {
        [$copy, $package] = TocBooks::openEpub2($this->fixture);
        $toc = $this->editor->read($copy, $package);

        $result = $this->editor->write($copy, $package, new EditorTocInput($toc['etag'], [
            ['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'fragment' => null, 'depth' => 1],
            ['title' => 'Section', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'sec', 'depth' => 2],
            ['title' => 'Deeper', 'path' => TocBooks::CHAPTER_2, 'fragment' => null, 'depth' => 3],
            ['title' => 'Two', 'path' => 'OEBPS/Text/Chapter 2.xhtml', 'fragment' => 'a b', 'depth' => 1],
        ]));

        $this->assertSame([TocBooks::NCX], $copy->getWrittenNames());
        $ncx = file_get_contents($copy->pathOf(TocBooks::NCX));
        $this->assertStringContainsString('<meta name="dtb:depth" content="3"/>', $ncx);
        $this->assertStringContainsString('<content src="Text/Chapter%202.xhtml#a%20b"/>', $ncx);
        $this->assertSame(['One', 'Section', 'Deeper', 'Two'], array_column($result['toc']['entries'], 'title'));
        $this->assertSame([1, 2, 3, 1], array_column($result['toc']['entries'], 'depth'));
        $this->assertSame('a b', $result['toc']['entries'][3]['fragment']);
    }

    public function testAnEpub3WithoutNcxGetsItsNavAndAWarning(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture, TocBooks::epub3Opf(withNcx: false), [TocBooks::NCX => null]);
        $toc = $this->editor->read($copy, $package);
        $this->assertNull($toc['ncx']);

        $result = $this->editor->write($copy, $package, new EditorTocInput($toc['etag'], [['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'depth' => 1]]));

        $this->assertSame([TocBooks::NAV], $copy->getWrittenNames());
        $this->assertStringContainsString('no NCX', $result['warnings'][0]);
    }

    public function testABookWithNeitherNavNorNcxIsRefused(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture, TocBooks::epub3Opf(withNcx: false, withNav: false), [TocBooks::NCX => null, TocBooks::NAV => null]);
        $toc = $this->editor->read($copy, $package);
        $this->assertNull($toc['source']);
        $this->assertStringContainsString('no navigation document', $toc['warnings'][0]);

        $this->expectException(EditorException::class);
        $this->expectExceptionMessage('neither a navigation document nor an NCX');
        $this->editor->write($copy, $package, new EditorTocInput($toc['etag'], [['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'depth' => 1]]));
    }

    public function testAnOldEtagIsAConflict(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);
        $etag = $this->editor->read($copy, $package)['etag'];
        $copy->write(TocBooks::NAV, str_replace('Chapter Two', 'Chapter 2', TocBooks::nav()));

        $this->expectException(EditorConflictException::class);
        $this->editor->write($copy, $package, new EditorTocInput($etag, [['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'depth' => 1]]));
    }

    public function testAHeadingThatChangedSinceTheProposalStopsEverything(): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);
        $etag = $this->editor->read($copy, $package)['etag'];
        $entries = self::fromProposal($this->editor->generate($copy, $package));
        // A heading added before the others: the indexes of the proposal point to other headings now
        $copy->write(TocBooks::CHAPTER_2, str_replace('<body>', '<body><h2>New</h2>', TocBooks::chapter2()));
        $before = [file_get_contents($copy->pathOf(TocBooks::CHAPTER_1)), file_get_contents($copy->pathOf(TocBooks::NAV))];

        try {
            $this->editor->write($copy, $package, new EditorTocInput($etag, $entries));
            $this->fail('The ids were added to other headings.');
        } catch (EditorException $e) {
            $this->assertStringContainsString('changed since the table of contents was generated', $e->getMessage());
        }
        $this->assertSame($before, [file_get_contents($copy->pathOf(TocBooks::CHAPTER_1)), file_get_contents($copy->pathOf(TocBooks::NAV))]);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string}>
     */
    public static function refusedEntries(): iterable
    {
        yield 'first entry nested' => [[['title' => 'A', 'path' => TocBooks::CHAPTER_1, 'depth' => 2]], 'nested deeper'];
        yield 'a level skipped' => [[['title' => 'A', 'path' => TocBooks::CHAPTER_1, 'depth' => 1], ['title' => 'B', 'path' => TocBooks::CHAPTER_1, 'depth' => 3]], 'nested deeper'];
        yield 'no title' => [[['title' => ' ', 'path' => TocBooks::CHAPTER_1, 'depth' => 1]], 'no title'];
        yield 'no target' => [[['title' => 'A', 'path' => '', 'depth' => 1]], 'no target'];
        yield 'outside the book' => [[['title' => 'A', 'path' => '../../etc/passwd', 'depth' => 1]], 'not a file of the book'];
        yield 'an id used in the page' => [[['title' => 'A', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'toc-1', 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'Chapter One']], 'already has an element with the id'];
        yield 'not an id' => [[['title' => 'A', 'path' => TocBooks::CHAPTER_1, 'fragment' => '1 two', 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'Chapter One']], 'cannot be an id'];
        yield 'a heading with another id' => [[['title' => 'A', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'other', 'depth' => 1, 'heading_index' => 1, 'heading_text' => 'A Section']], 'already has the id'];
        yield 'one heading, two ids' => [[
            ['title' => 'A', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'x1', 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'Chapter One'],
            ['title' => 'B', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'x2', 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'Chapter One'],
        ], 'two ids'];
        yield 'a heading of the nav' => [[['title' => 'A', 'path' => TocBooks::NAV, 'fragment' => 'x1', 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'Contents']], 'navigation document'];
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    #[DataProvider('refusedEntries')]
    public function testEntriesThatCannotBeWrittenAreRefusedBeforeAnythingIsWritten(array $entries, string $message): void
    {
        [$copy, $package] = TocBooks::openEpub3($this->fixture);
        $etag = $this->editor->read($copy, $package)['etag'];

        try {
            $this->editor->write($copy, $package, new EditorTocInput($etag, $entries));
            $this->fail('The entries were written.');
        } catch (EditorException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $copy->getWrittenNames());
    }

    public function testTheAnchorsOfAFileAreItsIds(): void
    {
        [$copy] = TocBooks::openEpub3($this->fixture);

        $anchors = $this->editor->anchors($copy, TocBooks::CHAPTER_1);

        $this->assertSame(TocBooks::CHAPTER_1, $anchors['path']);
        $this->assertFalse($anchors['truncated']);
        $this->assertSame([
            ['id' => 'toc-1', 'tag' => 'p', 'text' => 'Before'],
            ['id' => 'sec', 'tag' => 'h2', 'text' => 'A Section'],
        ], $anchors['anchors']);
        // A page that does not parse: the ids of its start tags
        $copy->write(TocBooks::BROKEN, '<html><body><p id="one">x<div class=\'c\' id=\'two\'></body>');
        $this->assertSame([['id' => 'one', 'tag' => 'p', 'text' => null], ['id' => 'two', 'tag' => 'div', 'text' => null]], $this->editor->anchors($copy, TocBooks::BROKEN)['anchors']);
    }

    /**
     * @return list<array{title: string, path: ?string, fragment: ?string, depth: int}>
     */
    private static function entries(array $toc): array
    {
        return array_map(static fn (array $entry): array => ['title' => $entry['title'], 'path' => $entry['path'], 'fragment' => $entry['fragment'], 'depth' => $entry['depth']], $toc['entries']);
    }

    /**
     * The entries the editor page makes of the proposal: every heading not excluded, nested by level (a jump from h1
     * to h3 is one level deeper), the new ids for the headings without one.
     *
     * @return list<array<string, mixed>>
     */
    private static function fromProposal(array $proposal): array
    {
        $entries = [];
        $levels = [];
        foreach ($proposal['headings'] as $heading) {
            if ($heading['excluded']) {
                continue;
            }
            while ($levels !== [] && end($levels) >= $heading['level']) {
                array_pop($levels);
            }
            $levels[] = $heading['level'];
            $entries[] = [
                'title' => $heading['title'],
                'path' => $heading['path'],
                'fragment' => $heading['id'] ?? $heading['new_id'],
                'depth' => count($levels),
                'heading_index' => $heading['id'] === null ? $heading['index'] : null,
                'heading_text' => $heading['id'] === null ? $heading['title'] : null,
            ];
        }

        return $entries;
    }
}
