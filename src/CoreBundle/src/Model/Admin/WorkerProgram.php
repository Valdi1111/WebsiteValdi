<?php

namespace App\CoreBundle\Model\Admin;

/**
 * A program of scripts/supervisor/programs.list that runs messenger:consume.
 */
final readonly class WorkerProgram
{
    /**
     * @param string       $name      name of the Supervisor program
     * @param list<string> $receivers arguments of messenger:consume: names or regular expressions of transports
     * @param int          $processes how many Supervisor keeps running
     */
    public function __construct(
        public string $name,
        public array $receivers,
        public int $processes,
    ) {
    }
}
