<?php

namespace App\Tests\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\EpubCheck\EpubCheckReport;
use App\BooksBundle\Service\Editor\EpubCheck\EpubCheckProblemMapper;
use App\Tests\BooksBundle\Model\EpubCheck\EpubCheckReportTest;
use PHPUnit\Framework\TestCase;

/**
 * EPUBCheck's report as the problems of the editor's ProblemList: one row per location, the entry names of the
 * working copy (percent-encoded paths decoded, the copy's own lookup), the .epub itself and unknown paths as the
 * whole book, FATAL/ERROR as errors and INFO/USAGE as infos, the occurrences only counted in one more row and in the
 * totals, sorted by severity, file, line and column.
 */
class EpubCheckProblemMapperTest extends TestCase
{
    private const array ENTRIES = [
        'mimetype',
        'META-INF/container.xml',
        'OEBPS/content.opf',
        'OEBPS/Text/chapter1.xhtml',
        'OEBPS/Text/chapter2.xhtml',
        'OEBPS/Text/Chapter ü 3.xhtml',
        'OEBPS/Styles/style.css',
        'OEBPS/nav.xhtml',
        'OEBPS/notes.txt',
    ];

    public function testTheReportBecomesTheProblemsOfTheWorkingCopy(): void
    {
        $result = (new EpubCheckProblemMapper())->map(EpubCheckReport::fromJson((string) file_get_contents(EpubCheckReportTest::FIXTURE)), $this->copy(), 'book.epub');

        $rows = array_map(fn (array $problem): array => [$problem['severity'], $problem['source'], $problem['path'], $problem['line'], $problem['column']], $result['problems']);
        $this->assertSame([
            ['error', 'CSS-008', 'OEBPS/Styles/style.css', 1, 13],
            ['error', 'RSC-007', 'OEBPS/Text/Chapter ü 3.xhtml', 3, 110],
            ['error', 'RSC-005', 'OEBPS/Text/chapter1.xhtml', 3, 27],
            ['error', 'RSC-005', 'OEBPS/Text/chapter2.xhtml', 3, 27],
            ['error', 'RSC-016', 'OEBPS/nav.xhtml', 2, 120],
            ['warning', 'RSC-017', null, null, null],
            ['warning', 'RSC-017', 'OEBPS/Text/chapter1.xhtml', 2, 53],
            ['warning', 'RSC-017', 'OEBPS/Text/chapter2.xhtml', 2, 53],
            ['warning', 'OPF-003', 'OEBPS/notes.txt', null, null],
            ['info', 'PKG-024', null, null, null],
        ], $rows);
        $this->assertSame(['error' => 5, 'warning' => 6, 'info' => 1], $result['counts']);
    }

    public function testTheMessagesAreEpubChecksOwn(): void
    {
        $problems = (new EpubCheckProblemMapper())->map(EpubCheckReport::fromJson((string) file_get_contents(EpubCheckReportTest::FIXTURE)), $this->copy(), 'book.epub')['problems'];

        $this->assertSame('Referenced resource "OEBPS/Images/missing.png" could not be found in the EPUB.', $problems[1]['message']);
        $this->assertSame('3 more occurrence(s) not listed by EPUBCheck: Warning while parsing file: The "head" element should have a "title" element.', $problems[5]['message']);
        // The .epub itself is the whole book: its name says nothing to the user
        $this->assertSame('Uncommon EPUB file extension.', $problems[9]['message']);
        $this->assertSame(['path', 'line', 'column', 'severity', 'message', 'source'], array_keys($problems[0]));
    }

    public function testPathsAreLookedUpLikeTheEditorsOwn(): void
    {
        $report = new EpubCheckReport('5.4.0', [
            $this->message('RSC-005', 'ERROR', 'oebps/text/CHAPTER1.xhtml', 4, 2),
            $this->message('RSC-005', 'ERROR', 'OEBPS/Text/Chapter%20u%CC%88%203.xhtml', 5, 1),
            $this->message('RSC-005', 'ERROR', 'OEBPS/Text/chapter2.xhtml#note', 6, 1),
        ]);

        $problems = (new EpubCheckProblemMapper())->map($report, $this->copy(), 'book.epub')['problems'];

        $this->assertSame(['OEBPS/Text/Chapter ü 3.xhtml', 'OEBPS/Text/chapter1.xhtml', 'OEBPS/Text/chapter2.xhtml'], array_column($problems, 'path'));
    }

    public function testAPathTheBookDoesNotHaveIsKeptInTheMessage(): void
    {
        $report = new EpubCheckReport('5.4.0', [
            $this->message('RSC-001', 'ERROR', 'OEBPS/Text/gone.xhtml', 3, 4),
            $this->message('PKG-016', 'WARNING', 'some/folder/book.epub', null, null),
        ]);

        $problems = (new EpubCheckProblemMapper())->map($report, $this->copy(), 'book.epub')['problems'];

        $this->assertSame([null, null], array_column($problems, 'path'));
        $this->assertSame([null, null], array_column($problems, 'line'));
        $this->assertSame('OEBPS/Text/gone.xhtml: RSC-001 text', $problems[0]['message']);
        $this->assertSame('PKG-016 text', $problems[1]['message']);
    }

    public function testSeveritiesAndAMessageWithoutLocation(): void
    {
        $report = new EpubCheckReport('5.4.0', [
            ['id' => 'OBS-001', 'severity' => 'USAGE', 'message' => 'Outdated', 'suggestion' => null, 'locations' => [], 'additional_locations' => 0],
            $this->message('PKG-008', 'FATAL', 'OEBPS/content.opf', 1, 1),
            $this->message('NEW-001', 'SOMETHING', 'OEBPS/content.opf', 2, 1),
        ]);

        $result = (new EpubCheckProblemMapper())->map($report, $this->copy(), 'book.epub');

        $this->assertSame(['error', 'info', 'info'], array_column($result['problems'], 'severity'));
        $this->assertSame(['OEBPS/content.opf', null, 'OEBPS/content.opf'], array_column($result['problems'], 'path'));
        $this->assertSame(['PKG-008', 'OBS-001', 'NEW-001'], array_column($result['problems'], 'source'));
        $this->assertSame(['error' => 1, 'warning' => 0, 'info' => 2], $result['counts']);
    }

    private function copy(): EpubWorkingCopy
    {
        return new EpubWorkingCopy('/nowhere', array_map(fn (string $name): array => ['name' => $name, 'sha1' => '', 'size' => 0], self::ENTRIES));
    }

    private function message(string $id, string $severity, ?string $path, ?int $line, ?int $column): array
    {
        return [
            'id' => $id,
            'severity' => $severity,
            'message' => $id . ' text',
            'suggestion' => null,
            'locations' => [['path' => $path, 'line' => $line, 'column' => $column, 'context' => null]],
            'additional_locations' => 0,
        ];
    }
}
