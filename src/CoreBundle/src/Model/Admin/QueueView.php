<?php

namespace App\CoreBundle\Model\Admin;

/**
 * A Messenger queue, as the background jobs admin page sees it (GET /api/admin/background-jobs).
 */
final readonly class QueueView
{
    /**
     * @param int                      $waiting         messages that a worker can take now
     * @param \DateTimeImmutable|null  $oldestWaitingAt since when the oldest one waits; null when none waits
     * @param int                      $delayed         messages that are not due yet: sent with a delay, or waiting for
     *                                                  their next automatic retry
     * @param int                      $failed          messages that failed for good in this queue
     * @param list<RunningMessageView> $running         oldest first
     */
    public function __construct(
        public string $name,
        public int $waiting,
        public ?\DateTimeImmutable $oldestWaitingAt,
        public int $delayed,
        public int $failed,
        public array $running,
    ) {
    }
}
