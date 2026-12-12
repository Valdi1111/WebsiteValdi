<?php

namespace App\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Exception\EpubCheckException;
use App\BooksBundle\Exception\EpubCheckTimeoutException;
use App\BooksBundle\Model\EpubCheck\EpubCheckReport;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the EPUBCheck jar installed by scripts/install-epubcheck.sh (README §6.13):
 *
 *     java -Xmx1g … -jar epubcheck.jar book.epub --json report.json --locale en --quiet
 *
 * - In the folder of the .epub, given by its name only: EPUBCheck writes the paths of the report relative to its
 *   working folder, so no path of the server ends up in the report (container-level messages name "book.epub").
 * - The report goes to a file: on stdout it would be mixed with EPUBCheck's own lines.
 * - The exit code is not the result: EPUBCheck exits with 1 when the book has errors. The run worked when it wrote a
 *   report that reads.
 * - English messages whatever the locale of the server (EPUBCheck translates them).
 * - The Java options suit the Raspberry Pi 5 (4 or 8 GB, shared with PHP-FPM, MySQL and Chromium): 1 GB of heap at
 *   most, the serial collector (one thread, the smallest footprint), and an exit at the first OutOfMemoryError
 *   rather than a JVM that crawls on.
 * - Stopped after $timeout seconds (10 minutes by default; a novel takes well under a minute).
 */
#[AsAlias(EpubCheckRunnerInterface::class)]
class JavaEpubCheckRunner implements EpubCheckRunnerInterface
{
    public const int DEFAULT_TIMEOUT = 600;
    public const array JAVA_OPTIONS = ['-Xmx1g', '-XX:+UseSerialGC', '-XX:+ExitOnOutOfMemoryError', '-Djava.awt.headless=true'];
    private const string REPORT = 'report.json';

    public function __construct(
        #[Autowire(env: 'BOOKS_EPUBCHECK_JAR')]
        private readonly string $jarPath,
        #[Autowire(env: 'BOOKS_EPUBCHECK_JAVA')]
        private readonly string $javaPath,
        private readonly int    $timeout = self::DEFAULT_TIMEOUT,
    ) {
    }

    public function isAvailable(): bool
    {
        return is_file($this->jarPath) && is_readable($this->jarPath) && $this->java() !== null;
    }

    public function check(string $epubPath): EpubCheckReport
    {
        $java = $this->java();
        if ($java === null || !is_file($this->jarPath) || !is_readable($this->jarPath)) {
            throw new EpubCheckException('EPUBCheck is not installed on the server.');
        }
        $folder = dirname($epubPath);
        $report = $folder . '/' . self::REPORT;
        @unlink($report);

        $process = new Process(
            [$java, ...self::JAVA_OPTIONS, '-jar', $this->jarPath, basename($epubPath), '--json', self::REPORT, '--locale', 'en', '--quiet'],
            $folder,
            // File names in UTF-8 even when the worker runs without a locale
            ['LC_ALL' => 'C.UTF-8'],
            null,
            $this->timeout,
        );
        try {
            try {
                $process->run();
            } catch (ProcessTimedOutException $e) {
                throw new EpubCheckTimeoutException(sprintf('EPUBCheck did not finish within %s: it was stopped.', self::duration($this->timeout)), 0, $e);
            } catch (ProcessException $e) {
                // Not started, or killed by a signal (the kernel's out-of-memory killer)
                throw new EpubCheckException('EPUBCheck could not run: ' . $e->getMessage(), 0, $e);
            }

            clearstatcache(true, $report);
            $json = is_file($report) ? file_get_contents($report) : false;
            if ($json === false || trim($json) === '') {
                throw new EpubCheckException($this->failure($process));
            }

            return EpubCheckReport::fromJson($json);
        } finally {
            @unlink($report);
        }
    }

    /**
     * The Java binary: the configured path, or looked up in PATH when the configuration gives a bare name ("java").
     */
    private function java(): ?string
    {
        if (!str_contains($this->javaPath, '/')) {
            return (new ExecutableFinder())->find($this->javaPath);
        }

        return is_file($this->javaPath) && is_executable($this->javaPath) ? $this->javaPath : null;
    }

    /**
     * Why a run that ended wrote no report, from what Java and EPUBCheck printed.
     */
    private function failure(Process $process): string
    {
        $output = trim($process->getErrorOutput() . "\n" . $process->getOutput());
        if (str_contains($output, 'OutOfMemoryError')) {
            return 'Java ran out of memory checking the book (1 GB at most).';
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line): bool => $line !== ''));
        $tail = implode(' ', array_slice($lines, -3));
        if (mb_strlen($tail) > 400) {
            $tail = '…' . mb_substr($tail, -400);
        }

        return sprintf('EPUBCheck wrote no report (exit code %s)%s', $process->getExitCode() ?? '?', $tail === '' ? '.' : ': ' . $tail);
    }

    private static function duration(int $seconds): string
    {
        return $seconds % 60 === 0
            ? sprintf('%d minute%s', $seconds / 60, $seconds === 60 ? '' : 's')
            : sprintf('%d second%s', $seconds, $seconds === 1 ? '' : 's');
    }
}
