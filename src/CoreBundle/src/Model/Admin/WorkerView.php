<?php

namespace App\CoreBundle\Model\Admin;

/**
 * A Messenger worker, as the background jobs admin page sees it (GET /api/admin/background-jobs).
 */
final readonly class WorkerView
{
    /**
     * @param string|null             $name      name of the Supervisor program; null for processes that are not in
     *                                           programs.list
     * @param list<string>            $queues    transports it reads, in their order; empty when the command line of a
     *                                           process that is not in programs.list names no existing transport
     * @param int                     $expected  processes of programs.list; 0 without a name
     * @param list<WorkerProcessView> $processes the running ones
     */
    public function __construct(
        public ?string $name,
        public array $queues,
        public int $expected,
        public array $processes,
    ) {
    }
}
