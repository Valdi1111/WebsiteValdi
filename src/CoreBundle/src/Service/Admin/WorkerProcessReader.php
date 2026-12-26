<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\WorkerProcessView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * The Messenger workers that run on this server, read from /proc (see "man 5 proc").
 *
 * A process can end between two reads: it is then skipped, hence the silenced errors.
 */
class WorkerProcessReader
{
    /** Unit of the start time in /proc/<pid>/stat (USER_HZ) */
    private const int CLOCK_TICKS_PER_SECOND = 100;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly ParameterBagInterface $parameters,
        private readonly string $procDir = '/proc',
    ) {
    }

    /**
     * @return list<WorkerProcessView> sorted by pid
     */
    public function getProcesses(): array
    {
        $pids = array_map(intval(...), array_filter(scandir($this->procDir), ctype_digit(...)));
        sort($pids);

        return array_values(array_filter(array_map($this->readProcess(...), $pids)));
    }

    /**
     * @return WorkerProcessView|null null when the process is not a worker of this project, or has just ended
     */
    private function readProcess(int $pid): ?WorkerProcessView
    {
        $receivers = self::parseReceivers((string) $this->read($pid.'/cmdline'));
        if ($receivers === null) {
            return null;
        }

        // Only readable for the processes of the same user; the others are kept
        $workingDir = @readlink($this->procDir.'/'.$pid.'/cwd');
        if ($workingDir !== false && $workingDir !== realpath($this->projectDir)) {
            return null;
        }

        $stat = $this->read($pid.'/stat');
        if ($stat === null || preg_match('/^VmRSS:\s+(\d+) kB$/m', (string) $this->read($pid.'/status'), $memory) !== 1) {
            return null;
        }

        // The start time is the field 22. The field 2, the name of the program in parentheses, can contain spaces and
        // parentheses: the fields are counted from the last one, after which comes the field 3
        $startedAfterBoot = intdiv((int) explode(' ', substr($stat, strrpos($stat, ')') + 2))[19], self::CLOCK_TICKS_PER_SECOND);
        $startedAt = $this->getBootTime() + $startedAfterBoot;

        return new WorkerProcessView(
            $receivers,
            $pid,
            \DateTimeImmutable::createFromTimestamp($startedAt),
            (int) $memory[1] * 1024,
            // Not with #[Autowire(param: ...)]: this parameter does not exist yet when the container is compiled
            $startedAt < $this->parameters->get('container.build_time'),
        );
    }

    /**
     * @return list<string>|null null when the command line is not the one of a Messenger worker
     */
    private static function parseReceivers(string $commandLine): ?array
    {
        $arguments = explode("\0", rtrim($commandLine, "\0"));
        $command = array_search('messenger:consume', $arguments, true);
        if ($command === false || !str_starts_with(basename($arguments[0]), 'php')) {
            return null;
        }

        return array_values(array_filter(
            array_slice($arguments, $command + 1),
            static fn (string $argument): bool => !str_starts_with($argument, '-'),
        ));
    }

    private function getBootTime(): int
    {
        preg_match('/^btime (\d+)$/m', (string) $this->read('stat'), $bootTime);

        return (int) $bootTime[1];
    }

    private function read(string $path): ?string
    {
        $content = @file_get_contents($this->procDir.'/'.$path);

        return $content === false ? null : $content;
    }
}
