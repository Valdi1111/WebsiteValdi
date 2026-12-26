<?php

namespace App\CoreBundle\Service\Admin;

use App\CoreBundle\Model\Admin\ScheduledTaskView;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Scheduled tasks of the background jobs admin page (/api/admin/background-jobs/schedule): the tasks of every schedule.
 */
class ScheduledTaskManager
{
    /**
     * @param ServiceProviderInterface<ScheduleProviderInterface> $schedules
     */
    public function __construct(
        #[AutowireLocator('scheduler.schedule_provider', indexAttribute: 'name')]
        private readonly ServiceProviderInterface $schedules,
        private readonly ScheduledRunRecorder $runs,
        private readonly MessageBusInterface $messageBus,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return list<ScheduledTaskView> next run first, then the tasks that never run again
     */
    public function getViews(): array
    {
        $views = [];
        foreach (array_keys($this->schedules->getProvidedServices()) as $scheduleName) {
            $schedule = $this->schedules->get($scheduleName)->getSchedule();
            $lastScheduledRun = $this->getCheckpointTime($schedule, $scheduleName);
            foreach ($schedule->getRecurringMessages() as $task) {
                $views[] = $this->createView($scheduleName, $task, $lastScheduledRun);
            }
        }
        usort($views, static fn (ScheduledTaskView $a, ScheduledTaskView $b): int => [$a->nextRunAt === null, $a->nextRunAt] <=> [$b->nextRunAt === null, $b->nextRunAt]);

        return $views;
    }

    public function find(string $schedule, string $id): ?RecurringMessage
    {
        return $this->schedules->has($schedule)
            ? array_find($this->schedules->get($schedule)->getSchedule()->getRecurringMessages(), static fn (RecurringMessage $task): bool => $task->getId() === $id)
            : null;
    }

    /**
     * Queues the task as the scheduler does, now. The next scheduled run stays the same.
     */
    public function run(string $schedule, RecurringMessage $task): void
    {
        $this->messageBus->dispatch($this->createEnvelope($schedule, $task));
    }

    private function createView(string $schedule, RecurringMessage $task, \DateTimeImmutable $lastScheduledRun): ScheduledTaskView
    {
        $envelope = $this->createEnvelope($schedule, $task);
        $message = $envelope->getMessage();
        $trigger = $task->getTrigger();
        $nextRunAt = $trigger->getNextRunDate($lastScheduledRun);

        return new ScheduledTaskView(
            $schedule,
            $task->getId(),
            $message::class,
            $message instanceof \Stringable ? (string) $message : null,
            (string) $trigger,
            $trigger instanceof CronExpressionTrigger ? $trigger->getTimezone() : null,
            $envelope->last(TransportNamesStamp::class)?->getTransportNames()[0] ?? null,
            $nextRunAt,
            $nextRunAt !== null && $nextRunAt < $this->clock->now()->sub(new \DateInterval('PT1M')),
            $this->runs->getLastRun($schedule, $task->getId()),
        );
    }

    /**
     * The message as the scheduler sends it to its queue. The ScheduledStamp records the run (ScheduledRunRecorder).
     */
    private function createEnvelope(string $schedule, RecurringMessage $task): Envelope
    {
        $context = new MessageContext($schedule, $task->getId(), $task->getTrigger(), $this->clock->now());
        [$message] = [...$task->getMessages($context)];
        $stamps = [new ScheduledStamp($context)];
        if ($message instanceof RedispatchMessage) {
            if ($message->transportNames) {
                $stamps[] = new TransportNamesStamp($message->transportNames);
            }
            $message = $message->envelope;
        }

        return Envelope::wrap($message, $stamps);
    }

    /**
     * Time of the last run that the scheduler queued, from the checkpoint it stores
     * (Symfony\Component\Scheduler\Generator\Checkpoint); now when it never ran. The next runs are counted from it, so
     * they are in the past when the scheduler is stopped.
     */
    private function getCheckpointTime(Schedule $schedule, string $name): \DateTimeImmutable
    {
        $now = $this->clock->now();
        $checkpoint = $schedule->getState()?->get('scheduler_checkpoint_'.$name, static function (ItemInterface $item, bool &$save): null {
            $save = false;

            return null;
        });

        // The element 3 is the exact time in UTC, missing in a checkpoint of before Symfony 8.2. The timezone of a
        // checkpoint is the one of the last run, and a trigger without a timezone uses the one of the date it gets
        return ($checkpoint[3] ?? $checkpoint[0] ?? $now)->setTimezone($now->getTimezone());
    }
}
