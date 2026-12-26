<?php

namespace App\Tests\CoreBundle;

use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A directory with the files of /proc that WorkerProcessReader reads. The system booted at BOOT_TIME.
 */
trait FakeProcDirTrait
{
    /** 2026-12-20 00:00:00 UTC */
    private const int BOOT_TIME = 1797724800;

    private ?string $procDir = null;

    private function createProcDir(): string
    {
        $this->procDir = sys_get_temp_dir().'/proc-test-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->procDir.'/stat', "cpu  1 2 3\nbtime ".self::BOOT_TIME."\nprocesses 4\n");
        // Not a process
        new Filesystem()->dumpFile($this->procDir.'/sys/kernel/ostype', "Linux\n");

        return $this->procDir;
    }

    /**
     * @param list<string> $commandLine
     * @param int          $startedAfterBoot seconds
     * @param int          $memory           kB
     * @param string|null  $workingDir       null when it cannot be read (process of another user)
     */
    private function addProcess(int $pid, array $commandLine, int $startedAfterBoot = 60, int $memory = 51200, ?string $workingDir = null): void
    {
        $files = new Filesystem();
        $dir = $this->procDir.'/'.$pid;
        $files->dumpFile($dir.'/cmdline', implode("\0", $commandLine)."\0");
        // Fields 1 to 23: the start time, in ticks of 1/100 second, is the field 22
        $files->dumpFile($dir.'/stat', sprintf("%d (php (worker) 1) S 1 %d 3 0 -1 4 5 6 7 8 9 10 11 12 20 0 1 0 %d 348471296\n", $pid, $pid, $startedAfterBoot * 100 + 99));
        $files->dumpFile($dir.'/status', "Name:\tphp\nVmPeak:\t  999999 kB\nVmRSS:\t   {$memory} kB\nThreads:\t1\n");
        if ($workingDir !== null) {
            symlink($workingDir, $dir.'/cwd');
        }
    }

    /**
     * @param string ...$arguments of messenger:consume, as Supervisor passes them
     *
     * @return list<string>
     */
    private static function workerCommandLine(string ...$arguments): array
    {
        return ['php', 'bin/console', 'messenger:consume', ...$arguments];
    }

    #[After]
    protected function removeProcDir(): void
    {
        if ($this->procDir !== null) {
            new Filesystem()->remove($this->procDir);
        }
    }
}
