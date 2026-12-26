<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\WorkerProgram;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The Messenger workers that must run: the programs of scripts/supervisor/programs.list, read with the same rules as
 * scripts/setup-supervisor.sh. Keep them the same.
 */
class WorkerProgramList
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/scripts/supervisor/programs.list')]
        private readonly string $file,
    ) {
    }

    /**
     * @return list<WorkerProgram> in the order of the file
     */
    public function getPrograms(): array
    {
        $programs = [];
        foreach (new \SplFileObject($this->file) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            [$type, $name, $queue, , $processes] = array_map(trim(...), explode('|', $line, 5)) + array_fill(0, 5, '');
            $prefix = match ($type) {
                'messenger', 'messenger-multi', 'messenger-download' => 'website-messenger-',
                'scheduler' => 'website-scheduler-',
                // "node", not a Messenger worker
                default => null,
            };
            if ($prefix !== null) {
                $programs[] = new WorkerProgram(
                    $prefix.$name,
                    preg_split('/\s+/', $queue),
                    // The templates of the other types ignore the number of processes
                    in_array($type, ['messenger-multi', 'messenger-download'], true) ? (int) $processes : 1,
                );
            }
        }

        return $programs;
    }
}
