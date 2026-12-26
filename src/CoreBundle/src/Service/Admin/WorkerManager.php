<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\WorkerProgram;
use App\CoreBundle\Model\Admin\WorkerView;
use Symfony\Component\Messenger\WorkerRestarter;

/**
 * Workers of the background jobs admin page (/api/admin/background-jobs): compares the programs that Supervisor must
 * run with the processes that run.
 */
class WorkerManager
{
    public function __construct(
        private readonly WorkerProgramList $programs,
        private readonly WorkerProcessReader $processes,
        private readonly TransportRegistry $transports,
        private readonly WorkerRestarter $workerRestarter,
    ) {
    }

    /**
     * @return list<WorkerView> in the order of programs.list, then one for each other list of queues that a process reads
     */
    public function getViews(): array
    {
        // A process does not know the program that started it: both read the same queues
        $processes = [];
        $queues = [];
        foreach ($this->processes->getProcesses() as $process) {
            $processQueues = $this->getQueues($process->receivers);
            $key = implode(' ', $processQueues);
            $queues[$key] = $processQueues;
            $processes[$key][] = $process;
        }

        $views = [];
        foreach ($this->programs->getPrograms() as $program) {
            $programQueues = $this->getProgramQueues($program);
            $key = implode(' ', $programQueues);
            $views[] = new WorkerView($program->name, $programQueues, $program->processes, $processes[$key] ?? []);
            unset($processes[$key]);
        }
        foreach ($processes as $key => $unlistedProcesses) {
            $views[] = new WorkerView(null, $queues[$key], 0, $unlistedProcesses);
        }

        return $views;
    }

    public function findProgram(string $name): ?WorkerProgram
    {
        return array_find($this->programs->getPrograms(), static fn (WorkerProgram $program): bool => $program->name === $name);
    }

    /**
     * Each process of the program stops after its current message, then Supervisor starts it again.
     */
    public function restart(WorkerProgram $program): void
    {
        ($this->workerRestarter)(...$this->getProgramQueues($program));
    }

    /**
     * @return non-empty-list<string> a name without a transport is kept, as messenger:consume does (and then fails):
     *                                without any name, WorkerRestarter would restart every worker
     */
    private function getProgramQueues(WorkerProgram $program): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn (string $receiver): array => $this->transports->match($receiver) ?: [$receiver],
            $program->receivers,
        ))));
    }

    /**
     * @param list<string> $receivers can also hold the value of an option ("--limit 100"), which is no transport
     *
     * @return list<string>
     */
    private function getQueues(array $receivers): array
    {
        return array_values(array_unique(array_merge(...array_map($this->transports->match(...), $receivers))));
    }
}
