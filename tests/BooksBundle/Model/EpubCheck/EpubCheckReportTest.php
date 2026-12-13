<?php

namespace App\Tests\BooksBundle\Model\EpubCheck;

use App\BooksBundle\Exception\EpubCheckException;
use App\BooksBundle\Model\EpubCheck\EpubCheckReport;
use PHPUnit\Framework\TestCase;

/**
 * EPUBCheck's JSON report as EPUBCheck 5.4.0 writes it (the fixture follows its CheckingReport: checker, publication,
 * items, messages with grouped locations): the version, each message with its ID, severity, text and locations,
 * -1 lines and columns as null, the occurrences only counted; a file that is not a report is refused.
 */
class EpubCheckReportTest extends TestCase
{
    public const string FIXTURE = __DIR__ . '/../../Service/Editor/EpubCheck/epubcheck-5.4.0-report.json';

    public function testTheReportOfEpubCheckIsRead(): void
    {
        $report = EpubCheckReport::fromJson((string) file_get_contents(self::FIXTURE));

        $this->assertSame('5.4.0', $report->version);
        $this->assertSame(['CSS-008', 'OPF-003', 'PKG-024', 'RSC-005', 'RSC-007', 'RSC-016', 'RSC-017'], array_column($report->messages, 'id'));
        $this->assertSame(['ERROR', 'WARNING', 'INFO', 'ERROR', 'ERROR', 'FATAL', 'WARNING'], array_column($report->messages, 'severity'));

        $rsc005 = $report->messages[3];
        $this->assertStringStartsWith('Error while parsing file: element "bogus" not allowed here', $rsc005['message']);
        $this->assertSame([
            ['path' => 'OEBPS/Text/chapter1.xhtml', 'line' => 3, 'column' => 27, 'context' => null],
            ['path' => 'OEBPS/Text/chapter2.xhtml', 'line' => 3, 'column' => 27, 'context' => null],
        ], $rsc005['locations']);
        $this->assertSame(0, $rsc005['additional_locations']);
        $this->assertNull($rsc005['suggestion']);
    }

    public function testUnknownLinesAndColumnsAreNull(): void
    {
        $report = EpubCheckReport::fromJson((string) file_get_contents(self::FIXTURE));

        $this->assertSame([['path' => 'OEBPS/notes.txt', 'line' => null, 'column' => null, 'context' => null]], $report->messages[1]['locations']);
    }

    public function testPathsAndContextsAreKeptAsEpubCheckWritesThem(): void
    {
        $report = EpubCheckReport::fromJson((string) file_get_contents(self::FIXTURE));

        // Percent-encoded by EPUBCheck, the non-ASCII letter escaped by its JSON writer
        $this->assertSame([['path' => 'OEBPS/Text/Chapter%20ü%203.xhtml', 'line' => 3, 'column' => 110, 'context' => '../Images/missing.png']], $report->messages[4]['locations']);
        $this->assertSame('book.epub', $report->messages[2]['locations'][0]['path']);
        $this->assertSame('For maximum compatibility, use ".epub".', $report->messages[2]['suggestion']);
    }

    public function testTheOccurrencesOnlyCountedAreKept(): void
    {
        $report = EpubCheckReport::fromJson((string) file_get_contents(self::FIXTURE));

        $this->assertCount(2, $report->messages[6]['locations']);
        $this->assertSame(3, $report->messages[6]['additional_locations']);
    }

    public function testAColumnWithoutItsLineIsDropped(): void
    {
        $report = EpubCheckReport::fromJson('{"messages": [{"ID": "X-001", "severity": "warning", "message": "m", "locations": [{"path": "", "line": -1, "column": 12}]}]}');

        $this->assertNull($report->version);
        $this->assertSame('WARNING', $report->messages[0]['severity']);
        $this->assertSame([['path' => null, 'line' => null, 'column' => null, 'context' => null]], $report->messages[0]['locations']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notReports(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated' => ['{"checker": {"checkerVersion": "5.4.0"}, "messages": [{"ID": "RSC-005"'];
        yield 'no messages' => ['{"checker": {"checkerVersion": "5.4.0"}}'];
        yield 'not an object' => ['"report"'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notReports')]
    public function testAFileThatIsNotAReportIsRefused(string $json): void
    {
        $this->expectException(EpubCheckException::class);

        EpubCheckReport::fromJson($json);
    }
}
