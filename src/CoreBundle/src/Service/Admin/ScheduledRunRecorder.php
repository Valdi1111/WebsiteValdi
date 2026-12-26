<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\ScheduledRunView;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/**
 * Records the last run of each scheduled task, for the background jobs admin page.
 *
 * A task goes through two workers: the one of the schedules, which only sends the message to its queue, then the one of
 * the queue, which runs it. The ScheduledStamp stays on the message in the queue and names the task.
 *
 * The runs are in a cache pool: a pool logs a failed write and does not throw, so this never stops a worker. When the
 * pool is lost, a task has no last run until it runs again.
 */
class ScheduledRunRecorder
{
    /** @var \WeakMap<ScheduledStamp, \DateTimeImmutable> start of the runs of this worker */
    private \WeakMap $startedAt;

    public function __construct(
        #[Target('core.scheduled_runs.cache')]
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
    ) {
        $this->startedAt = new \WeakMap();
    }

    public function getLastRun(string $schedule, string $id): ?ScheduledRunView
    {
        return $this->cache->getItem(self::key($schedule, $id))->get();
    }

    #[AsEventListener]
    public function onMessageReceived(WorkerMessageReceivedEvent $event): void
    {
        $stamp = $event->getEnvelope()->last(ScheduledStamp::class);
        // With a RedispatchStamp, the worker of the schedules only sends the message to its queue
        if ($stamp === null || $event->getEnvelope()->last(RedispatchStamp::class) !== null) {
            return;
        }

        $this->startedAt[$stamp] = $this->clock->now();
        $this->save($stamp, new ScheduledRunView('running', $this->startedAt[$stamp]));
    }

    #[AsEventListener]
    public function onMessageHandled(WorkerMessageHandledEvent $event): void
    {
        // Without a HandledStamp, the message was only sent to its queue
        if ($event->getEnvelope()->last(HandledStamp::class) !== null) {
            $this->saveEnd($event->getEnvelope(), 'succeeded');
        }
    }

    #[AsEventListener]
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $this->saveEnd($event->getEnvelope(), $event->willRetry() ? 'retrying' : 'failed');
    }

    /**
     * @param 'succeeded'|'retrying'|'failed' $status
     */
    private function saveEnd(Envelope $envelope, string $status): void
    {
        $stamp = $envelope->last(ScheduledStamp::class);
        if ($stamp === null) {
            return;
        }

        $now = $this->clock->now();
        // No start when the worker of the schedules could not send the message to its queue
        $startedAt = $this->startedAt[$stamp] ?? $now;
        $this->save($stamp, new ScheduledRunView($status, $startedAt, round((float) $now->format('U.u') - (float) $startedAt->format('U.u'), 3)));
    }

    private function save(ScheduledStamp $stamp, ScheduledRunView $run): void
    {
        $this->cache->save($this->cache->getItem(self::key($stamp->messageContext->name, $stamp->messageContext->id))->set($run));
    }

    private static function key(string $schedule, string $id): string
    {
        return $schedule.'.'.$id;
    }
}
