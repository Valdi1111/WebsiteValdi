<?php

namespace App\Tests\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\WorkerProcessView;
use App\CoreBundle\Service\Admin\WorkerProcessReader;
use App\Tests\CoreBundle\FakeProcDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Filesystem\Filesystem;

class WorkerProcessReaderTest extends TestCase
{
    use FakeProcDirTrait;

    /** Seconds after the boot */
    private const int CONTAINER_BUILT = 1000;

    protected function setUp(): void
    {
        $this->createProcDir();
    }

    /**
     * @return list<WorkerProcessView>
     */
    private function getProcesses(): array
    {
        $parameters = new ParameterBag(['container.build_time' => self::BOOT_TIME + self::CONTAINER_BUILT]);

        return new WorkerProcessReader(__DIR__, $parameters, $this->procDir)->getProcesses();
    }

    public function testReadsTheWorkersSortedByPid(): void
    {
        $this->addProcess(1002, self::workerCommandLine('core_chat', '-vv', '--limit=100'), 3600, 40960);
        $this->addProcess(201, self::workerCommandLine('elementagames', 'hoyoverse', '-vv', '--limit=100', '--time-limit=3600'), 86400, 51200);

        $this->assertEquals([
            new WorkerProcessView(['elementagames', 'hoyoverse'], 201, new \DateTimeImmutable('2026-12-21T00:00:00Z'), 52428800, false),
            new WorkerProcessView(['core_chat'], 1002, new \DateTimeImmutable('2026-12-20T01:00:00Z'), 41943040, false),
        ], $this->getProcesses());
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function commandLines(): iterable
    {
        yield 'absolute path and version' => [['/usr/bin/php8.5', '-d', 'memory_limit=1G', '/var/www/site/bin/console', 'messenger:consume', 'core_async'], true];
        yield 'another command' => [['php', 'bin/console', 'messenger:stats', 'core_async'], false];
        yield 'shell that holds the whole command in one argument' => [['bash', '-c', 'php bin/console messenger:consume core_async'], false];
        yield 'not PHP' => [['grep', 'messenger:consume', 'core_async'], false];
        yield 'parent of the worker' => [['sudo', '-u', 'www-data', 'php', 'bin/console', 'messenger:consume', 'core_async'], false];
        yield 'kernel thread' => [[], false];
    }

    /**
     * @param list<string> $commandLine
     */
    #[DataProvider('commandLines')]
    public function testRecognizesAWorkerByItsCommandLine(array $commandLine, bool $isWorker): void
    {
        $this->addProcess(10, $commandLine);

        $this->assertSame($isWorker ? [['core_async']] : [], array_column($this->getProcesses(), 'receivers'));
    }

    public function testSkipsTheWorkersOfAnotherCheckout(): void
    {
        $this->addProcess(1, self::workerCommandLine('core_async'), workingDir: __DIR__);
        $this->addProcess(2, self::workerCommandLine('core_async'), workingDir: \dirname(__DIR__));
        // Of another user: its working directory cannot be read
        $this->addProcess(3, self::workerCommandLine('core_async'));

        $this->assertSame([1, 3], array_column($this->getProcesses(), 'pid'));
    }

    public function testAWorkerStartedBeforeTheContainerWasBuiltIsOutdated(): void
    {
        $this->addProcess(1, self::workerCommandLine('core_async'), self::CONTAINER_BUILT - 1);
        $this->addProcess(2, self::workerCommandLine('core_async'), self::CONTAINER_BUILT);

        $this->assertSame([true, false], array_column($this->getProcesses(), 'outdated'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesOfAProcess(): iterable
    {
        yield 'command line' => ['cmdline'];
        yield 'stat' => ['stat'];
        yield 'status' => ['status'];
    }

    #[DataProvider('filesOfAProcess')]
    public function testSkipsAProcessThatEndsWhileItIsRead(string $missingFile): void
    {
        $this->addProcess(1, self::workerCommandLine('core_async'));
        $this->addProcess(2, self::workerCommandLine('core_async'));
        new Filesystem()->remove($this->procDir.'/1/'.$missingFile);

        $this->assertSame([2], array_column($this->getProcesses(), 'pid'));
    }
}
