<?php

namespace App\Tests\MangaBundle\Command;

use App\MangaBundle\Command\MangaScanCommand;
use App\MangaBundle\Service\ListLinker;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\ScanProgress;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * manga:scan: what it prints, the exit code (a broken archive is no failure, or the queue would scan again), and the
 * worker it runs on at night. MangaScannerTest covers the scan.
 */
class MangaScanCommandTest extends TestCase
{
    private ScanProgress $progress;
    private int $linked = 0;

    protected function setUp(): void
    {
        $this->progress = new ScanProgress(new ArrayAdapter());
    }

    public function testItPrintsTheResult(): void
    {
        $tester = $this->tester('/manga', ['errors' => [['series' => 'A', 'part' => 'Chapter 1', 'error' => 'Broken file.']]]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('Broken file.', $tester->getDisplay());
        $this->assertStringContainsString('3 series: 2 part(s) added, 1 updated, 4 missing, 1 error(s).', $tester->getDisplay());
        $this->assertSame(1, $this->linked, 'A new series may be in the list');
    }

    public function testAFolderThatCannotBeReached(): void
    {
        $tester = $this->tester('/manga', ['status' => 'failed', 'error' => 'The manga folder cannot be reached.']);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('The manga folder cannot be reached.', $tester->getDisplay());
        $this->assertSame(0, $this->linked);
    }

    public function testASiteWithoutManga(): void
    {
        $tester = $this->tester('', ['status' => 'failed']);

        $this->assertSame(Command::SUCCESS, $tester->execute([]), 'Or the task of the night would fail on every server without manga');
        $this->assertStringContainsString('MANGA_BASE_FOLDER', $tester->getDisplay());
    }

    public function testAScanQueuedByTheSiteEndsInAWorkerWithoutTheFolder(): void
    {
        $queued = $this->progress->queue();

        $this->assertSame(Command::SUCCESS, $this->tester('', [])->execute([]));

        $scan = $this->progress->get();
        $this->assertSame([$queued['id'], 'failed'], [$scan['id'], $scan['status']], 'Or "Scan" would stay disabled for a day');
        $this->assertStringContainsString('Restart the workers', $scan['error']);

        $this->tester('', [])->execute([]);
        $this->assertSame($scan, $this->progress->get());
    }

    public function testAtNightASiteWithoutMangaHasNoScanToShow(): void
    {
        $this->tester('', [])->execute([]);

        $this->assertNull($this->progress->get());
    }

    public function testItRunsAtNightOnTheSharedWorker(): void
    {
        $tasks = new \ReflectionClass(MangaScanCommand::class)->getAttributes(AsCronTask::class);

        $this->assertCount(1, $tasks);
        $this->assertSame(['0 5 * * *', 'core_async'], [$tasks[0]->newInstance()->expression, $tasks[0]->newInstance()->transports]);
    }

    /**
     * @param array<string, mixed> $result what differs from a scan without anything to say
     */
    private function tester(string $folder, array $result): CommandTester
    {
        $scanner = $this->createStub(MangaScanner::class);
        $scanner->method('scan')->willReturn($result + ['id' => 'a', 'status' => 'completed', 'total' => 3, 'processed' => 3, 'added' => 2, 'updated' => 1, 'missing' => 4, 'errors' => [], 'error' => null]);

        $linker = $this->createStub(ListLinker::class);
        $linker->method('link')->willReturnCallback(function (): array {
            ++$this->linked;

            return ['linked' => 0, 'added' => 0];
        });

        return new CommandTester(new MangaScanCommand(new MangaFolder($folder), $scanner, $this->progress, $linker));
    }
}
