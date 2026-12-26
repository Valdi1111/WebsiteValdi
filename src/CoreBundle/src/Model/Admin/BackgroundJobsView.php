<?php

namespace App\CoreBundle\Model\Admin;

/**
 * The workers and the queues of the background jobs admin page (GET /api/admin/background-jobs).
 */
final readonly class BackgroundJobsView
{
    /**
     * @param list<WorkerView> $workers     in the order of programs.list, then the ones that are not in it
     * @param list<QueueView>  $queues      in the order the workers read them, then the ones that no worker reads
     * @param int              $failedTotal every failed message, also the unreadable ones that name no queue
     */
    public function __construct(
        public array $workers,
        public array $queues,
        public int $failedTotal,
    ) {
    }
}
