<?php

namespace App\CoreBundle\Model\Admin;

/**
 * A scheduled task, as the background jobs admin page sees it (GET /api/admin/background-jobs/schedule).
 */
final readonly class ScheduledTaskView
{
    /**
     * @param string                  $id        unique only within its schedule
     * @param string|null             $detail    what tells apart the tasks of the same class: a command line, a region
     * @param string|null             $timezone  of the trigger; null when it runs in the timezone of the server
     * @param string|null             $queue     null when the task names no transport
     * @param \DateTimeImmutable|null $nextRunAt null when it never runs again
     * @param bool                    $overdue   whether the scheduler did not queue the task when it was due
     * @param ScheduledRunView|null   $lastRun   null when no worker recorded a run yet
     */
    public function __construct(
        public string $schedule,
        public string $id,
        public string $messageClass,
        public ?string $detail,
        public string $trigger,
        public ?string $timezone,
        public ?string $queue,
        public ?\DateTimeImmutable $nextRunAt,
        public bool $overdue,
        public ?ScheduledRunView $lastRun,
    ) {
    }
}
