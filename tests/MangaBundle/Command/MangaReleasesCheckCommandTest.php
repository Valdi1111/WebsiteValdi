<?php

namespace App\Tests\MangaBundle\Command;

use App\MangaBundle\Command\MangaReleasesCheckCommand;
use App\MangaBundle\Service\Release\ReleaseChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * manga:releases:check: what it prints, the exit code (an error on one series is no failure, or the queue would run the
 * whole check again), and the worker it runs on at night. ReleaseCheckerTest covers the check.
 */
class MangaReleasesCheckCommandTest extends TestCase
{
    public function testItPrintsTheResult(): void
    {
        $tester = $this->tester(['unlinked' => [['id' => 5, 'library_id' => 1, 'title' => 'Citrus']], 'errors' => [['id' => 6, 'library_id' => 1, 'title' => 'Broken']]]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('* Citrus', $tester->getDisplay());
        $this->assertStringContainsString('* Broken', $tester->getDisplay());
        $this->assertStringContainsString('9 of 9 series checked, 1 not matched, 1 error(s).', $tester->getDisplay());
    }

    public function testAnUnreachableSite(): void
    {
        $tester = $this->tester(['status' => 'failed', 'error' => 'MangaBaka cannot be reached: try again later.']);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('MangaBaka cannot be reached', $tester->getDisplay());
    }

    public function testItRunsAtNightOnTheSharedWorker(): void
    {
        $tasks = new \ReflectionClass(MangaReleasesCheckCommand::class)->getAttributes(AsCronTask::class);

        $this->assertCount(1, $tasks);
        $this->assertSame(['30 5 * * *', 'operations_async'], [$tasks[0]->newInstance()->expression, $tasks[0]->newInstance()->transports]);
    }

    /**
     * @param array<string, mixed> $result what differs from a check without anything to say
     */
    private function tester(array $result): CommandTester
    {
        $checker = $this->createStub(ReleaseChecker::class);
        $checker->method('check')->willReturn($result + ['id' => 'a', 'status' => 'completed', 'total' => 9, 'processed' => 9, 'unlinked' => [], 'errors' => [], 'error' => null]);

        return new CommandTester(new MangaReleasesCheckCommand($checker));
    }
}
