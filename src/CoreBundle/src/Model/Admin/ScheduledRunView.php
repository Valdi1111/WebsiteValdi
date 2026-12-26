<?php

namespace App\CoreBundle\Model\Admin;

/**
 * Last run of a scheduled task, as the workers saw it (ScheduledRunRecorder).
 *
 * "succeeded" is about the message of the schedule only: most game tasks queue one message for each profile, and those
 * can still fail.
 */
final readonly class ScheduledRunView
{
    /**
     * @param 'running'|'succeeded'|'retrying'|'failed' $status    retrying: failed, and queued again for an automatic retry
     * @param \DateTimeImmutable                        $startedAt start of the last attempt
     * @param float|null                                $duration  of the last attempt, in seconds; null while running
     */
    public function __construct(
        public string $status,
        public \DateTimeImmutable $startedAt,
        public ?float $duration = null,
    ) {
    }
}
