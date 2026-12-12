<?php

namespace App\Tests\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Exception\EpubCheckException;
use App\BooksBundle\Exception\EpubCheckTimeoutException;
use App\BooksBundle\Service\Editor\EpubCheck\JavaEpubCheckRunner;
use App\Tests\BooksBundle\Model\EpubCheck\EpubCheckReportTest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The process around EPUBCheck, with a shell script in place of Java (EPUBCheck itself never runs in the tests):
 * - the command (Java options, the jar, the .epub by its name in its own folder, the report file, English) and its
 *   environment;
 * - a report read whatever the exit code (EPUBCheck exits with 1 for a book with errors), then removed;
 * - no report: the reason from what Java printed (out of memory, the last lines);
 * - the time limit;
 * - EPUBCheck or Java missing.
 */
class JavaEpubCheckRunnerTest extends TestCase
{
    private string $dir;
    private string $jar;
    private string $epub;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/books-epubcheck-runner-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/opt', 0777, true);
        mkdir($this->dir . '/run', 0777, true);
        $this->jar = $this->dir . '/opt/epubcheck.jar';
        file_put_contents($this->jar, 'not really a jar');
        $this->epub = $this->dir . '/run/book.epub';
        file_put_contents($this->epub, 'not really an epub');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testTheReportIsReadWhateverTheExitCode(): void
    {
        $java = $this->java(<<<'SH'
            printf '%s\n' "$@" > "$OUT/args"
            pwd > "$OUT/cwd"
            printf '%s' "$LC_ALL" > "$OUT/locale"
            while [ $# -gt 0 ]; do
              if [ "$1" = "--json" ]; then cp "$FIXTURE" "$2"; fi
              shift
            done
            echo "Check finished with errors" >&2
            exit 1
            SH);

        $report = (new JavaEpubCheckRunner($this->jar, $java))->check($this->epub);

        $this->assertSame('5.4.0', $report->version);
        $this->assertCount(7, $report->messages);
        $this->assertSame(
            [...JavaEpubCheckRunner::JAVA_OPTIONS, '-jar', $this->jar, 'book.epub', '--json', 'report.json', '--locale', 'en', '--quiet'],
            explode("\n", trim((string) file_get_contents($this->dir . '/args'))),
        );
        $this->assertSame(realpath($this->dir . '/run'), trim((string) file_get_contents($this->dir . '/cwd')));
        $this->assertSame('C.UTF-8', file_get_contents($this->dir . '/locale'));
        $this->assertFileDoesNotExist($this->dir . '/run/report.json');
        $this->assertFileExists($this->epub);
    }

    public function testJavaOutOfMemoryIsSaidSo(): void
    {
        $java = $this->java(<<<'SH'
            echo "Terminating due to java.lang.OutOfMemoryError: Java heap space" >&2
            exit 3
            SH);

        $this->expectExceptionObject(new EpubCheckException('Java ran out of memory checking the book (1 GB at most).'));

        (new JavaEpubCheckRunner($this->jar, $java))->check($this->epub);
    }

    public function testWithoutAReportTheLastLinesArePartOfTheReason(): void
    {
        $java = $this->java(<<<'SH'
            echo "Exception in thread \"main\" java.lang.UnsupportedClassVersionError: com/adobe/epubcheck/tool/Checker" >&2
            echo "  has been compiled by a more recent version of the Java Runtime" >&2
            exit 2
            SH);

        try {
            (new JavaEpubCheckRunner($this->jar, $java))->check($this->epub);
            $this->fail('A run without a report gave a report.');
        } catch (EpubCheckException $e) {
            $this->assertStringStartsWith('EPUBCheck wrote no report (exit code 2): Exception in thread "main" java.lang.UnsupportedClassVersionError', $e->getMessage());
            $this->assertStringEndsWith('has been compiled by a more recent version of the Java Runtime', $e->getMessage());
        }
    }

    public function testAnUnreadableReportIsAFailure(): void
    {
        $java = $this->java(<<<'SH'
            printf '{"messages": [' > report.json
            exit 1
            SH);

        $this->expectException(EpubCheckException::class);
        $this->expectExceptionMessage('The report of EPUBCheck cannot be read');

        (new JavaEpubCheckRunner($this->jar, $java))->check($this->epub);
    }

    public function testARunBeyondItsTimeIsStopped(): void
    {
        $java = $this->java(<<<'SH'
            exec sleep 10
            SH);
        $started = microtime(true);

        try {
            (new JavaEpubCheckRunner($this->jar, $java, timeout: 1))->check($this->epub);
            $this->fail('The run was not stopped.');
        } catch (EpubCheckTimeoutException $e) {
            $this->assertSame('EPUBCheck did not finish within 1 second: it was stopped.', $e->getMessage());
        }
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function testTheTimeLimitIsToldInMinutes(): void
    {
        $duration = new \ReflectionMethod(JavaEpubCheckRunner::class, 'duration');

        $this->assertSame('10 minutes', $duration->invoke(null, JavaEpubCheckRunner::DEFAULT_TIMEOUT));
        $this->assertSame('1 minute', $duration->invoke(null, 60));
        $this->assertSame('90 seconds', $duration->invoke(null, 90));
    }

    public function testWithoutEpubCheckOrJavaNothingRuns(): void
    {
        $java = $this->java('touch "$OUT/ran"');

        $this->assertTrue((new JavaEpubCheckRunner($this->jar, $java))->isAvailable());
        $this->assertFalse((new JavaEpubCheckRunner($this->dir . '/opt/missing.jar', $java))->isAvailable());
        $this->assertFalse((new JavaEpubCheckRunner($this->jar, $this->dir . '/opt/missing-java'))->isAvailable());
        $this->assertFalse((new JavaEpubCheckRunner($this->jar, $this->jar))->isAvailable(), 'The jar is not executable.');
        $this->assertFalse((new JavaEpubCheckRunner($this->jar, 'no-such-java-binary-anywhere'))->isAvailable());

        try {
            (new JavaEpubCheckRunner($this->dir . '/opt/missing.jar', $java))->check($this->epub);
            $this->fail('EPUBCheck ran without its jar.');
        } catch (EpubCheckException $e) {
            $this->assertSame('EPUBCheck is not installed on the server.', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->dir . '/ran');
    }

    public function testABareJavaNameIsLookedUpInThePath(): void
    {
        $this->assertTrue((new JavaEpubCheckRunner($this->jar, 'sh'))->isAvailable());
    }

    /**
     * A fake "java": a shell script that gets EPUBCheck's arguments, with $OUT (the test folder) and $FIXTURE (a real
     * report of EPUBCheck 5.4.0) in its environment.
     */
    private function java(string $body): string
    {
        $path = $this->dir . '/opt/java';
        file_put_contents($path, sprintf("#!/bin/sh\nOUT=%s\nFIXTURE=%s\n%s\n", escapeshellarg($this->dir), escapeshellarg((string) realpath(EpubCheckReportTest::FIXTURE)), $body));
        chmod($path, 0755);

        return $path;
    }
}
