<?php

namespace App\Tests\CoreBundle\Service\Admin;

use App\AnimeBundle\Service\EpisodeDownloadManager;
use App\CoreBundle\Model\Admin\ScheduledRunView;
use App\CoreBundle\Model\Admin\ScheduledTaskView;
use App\CoreBundle\Service\Admin\ScheduledRunRecorder;
use App\CoreBundle\Service\Admin\ScheduledTaskManager;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage;
use App\GryphlineBundle\Message\Batch\DailiesReminderBatchMessage;
use App\GryphlineBundle\Message\Batch\SkportMissedCheckInBatchMessage;
use App\GryphlineBundle\Message\Batch\StaminaCheckBatchMessage;
use App\GryphlineBundle\Message\Profile\DailiesReminderProfileMessage;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

/**
 * The last run of the scheduled tasks, recorded by real workers with the bus, the listeners and the handlers of the
 * site. The queues are in memory, but they encode, sign and decode the messages as the ones of the database do.
 */
class ScheduledRunRecorderTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-26 13:59:59', new \DateTimeZone('Europe/Rome')));
        static::getContainer()->get('core.scheduled_runs.cache')->clear();
        self::useSerializedQueue('library_async');
        self::useSerializedQueue('gryphline');
        self::useSerializedQueue('gryphline_redeem');
    }

    private static function useSerializedQueue(string $name): void
    {
        // The serializer of the transports is not reachable, except in the only one that uses it in the test environment
        $serializer = new \ReflectionProperty(InMemoryTransport::class, 'serializer')->getValue(self::getMessengerTransport('core_failed'));
        self::assertNotNull($serializer);
        static::getContainer()->set('messenger.transport.'.$name, new InMemoryTransport($serializer, static::getContainer()->get('clock')));
    }

    /**
     * @param \Closure(): list<array{id: int, gameBiz: string}> $findProfiles called by the handler of each task
     */
    private function useProfiles(\Closure $findProfiles): void
    {
        $repository = $this->createStub(GryphlineGameProfileRepository::class);
        $repository->method('findEligibleProfileIds')->willReturnCallback($findProfiles);
        static::getContainer()->set(GryphlineGameProfileRepository::class, $repository);
    }

    private static function manager(): ScheduledTaskManager
    {
        return static::getContainer()->get(ScheduledTaskManager::class);
    }

    private static function task(string $messageClass, ?string $detail = null): ScheduledTaskView
    {
        return array_find(self::manager()->getViews(), static fn (ScheduledTaskView $task): bool => $task->messageClass === $messageClass && $task->detail === $detail);
    }

    private static function runNow(ScheduledTaskView $task): void
    {
        self::manager()->run($task->schedule, self::manager()->find($task->schedule, $task->id));
    }

    private static function time(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-26 '.$time, new \DateTimeZone('Europe/Rome'));
    }

    public function testRecordsTheRunOfTheWorkerThatHandlesTheTask(): void
    {
        $task = self::task(DailiesReminderBatchMessage::class, 'SEA');
        $whileRunning = null;
        $this->useProfiles(static function () use (&$whileRunning): array {
            $whileRunning = self::task(DailiesReminderBatchMessage::class, 'SEA')->lastRun;
            static::getContainer()->get('clock')->sleep(1.5);

            return [['id' => 7, 'gameBiz' => 'endfield_global']];
        });
        self::runNow($task);
        $this->assertNull(self::task(DailiesReminderBatchMessage::class, 'SEA')->lastRun);

        self::consumeQueuedMessages('gryphline', 1);

        $this->assertEquals(new ScheduledRunView('running', self::time('13:59:59')), $whileRunning);
        $this->assertEquals(new ScheduledRunView('succeeded', self::time('13:59:59'), 1.5), self::task(DailiesReminderBatchMessage::class, 'SEA')->lastRun);
        // The task of the other region did not run
        $this->assertNull(self::task(DailiesReminderBatchMessage::class, 'US_EU')->lastRun);

        // The messages of the profiles are not runs of the task
        $queued = self::getQueuedMessages('gryphline');
        $this->assertCount(1, $queued);
        $this->assertInstanceOf(DailiesReminderProfileMessage::class, $queued[0]->getMessage());
        $this->assertNull($queued[0]->last(ScheduledStamp::class));
    }

    public function testRecordsTheRetriesThenTheFailure(): void
    {
        $task = self::task(StaminaCheckBatchMessage::class);
        $this->useProfiles(static fn (): never => throw new \RuntimeException('Database gone'));
        self::runNow($task);

        self::consumeQueuedMessages('gryphline', 1);

        $this->assertEquals(new ScheduledRunView('retrying', self::time('13:59:59'), 0.0), self::task(StaminaCheckBatchMessage::class)->lastRun);

        try {
            self::consumeQueuedMessages('gryphline');
            $this->fail('The last retry must fail.');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('Database gone', $e->getMessage());
        }

        $this->assertEquals(new ScheduledRunView('failed', self::time('13:59:59'), 0.0), self::task(StaminaCheckBatchMessage::class)->lastRun);
    }

    public function testTheWorkerOfTheSchedulesRecordsNoRun(): void
    {
        $this->useProfiles(static fn (): array => []);
        $scheduler = new Worker(
            ['scheduler_gryphline' => static::getContainer()->get('messenger.transport.scheduler_gryphline')],
            static::getContainer()->get('messenger.routable_message_bus'),
            static::getContainer()->get('event_dispatcher'),
        );
        $scheduler->run(['stop_when_empty' => true]);
        static::getContainer()->get('clock')->sleep(2);
        $scheduler->run(['stop_when_empty' => true]);

        // The tasks due at 14:00 are in the queue (21:00 in the SEA region), and no worker ran them yet
        $classesIn = static fn (string $queue): array => array_map(static fn (Envelope $envelope): string => $envelope->getMessage()::class, self::getQueuedMessages($queue));
        $this->assertSame([SkportMissedCheckInBatchMessage::class, StaminaCheckBatchMessage::class, DailiesReminderBatchMessage::class], $classesIn('gryphline'));
        // The pauses of the redemption do not hold the other tasks
        $this->assertSame([CodeRedeemBatchMessage::class], $classesIn('gryphline_redeem'));
        $lastRuns = static fn (): array => array_filter(array_map(static fn (ScheduledTaskView $task): ?ScheduledRunView => $task->lastRun, self::manager()->getViews()));
        $this->assertSame([], $lastRuns());

        self::consumeQueuedMessages('gryphline');

        $this->assertCount(3, $lastRuns());
        $this->assertSame('succeeded', self::task(SkportMissedCheckInBatchMessage::class)->lastRun?->status);
        $this->assertSame('succeeded', self::task(StaminaCheckBatchMessage::class)->lastRun?->status);
        $this->assertSame('succeeded', self::task(DailiesReminderBatchMessage::class, 'SEA')->lastRun?->status);
    }

    public function testRecordsATaskThatTheSchedulerCouldNotQueue(): void
    {
        $recorder = static::getContainer()->get(ScheduledRunRecorder::class);
        $context = new MessageContext('default', 'a1b2c3d4', new CronExpressionTrigger(), self::time('14:00'));
        $envelope = new Envelope(new \stdClass(), [new ScheduledStamp($context), new RedispatchStamp()]);

        $recorder->onMessageReceived(new WorkerMessageReceivedEvent($envelope, 'scheduler_default'));
        $this->assertNull($recorder->getLastRun('default', 'a1b2c3d4'));
        $recorder->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'scheduler_default', new \RuntimeException('Database gone')));

        $this->assertEquals(new ScheduledRunView('failed', self::time('13:59:59'), 0.0), $recorder->getLastRun('default', 'a1b2c3d4'));
    }

    /**
     * The handler of the scheduled commands refuses a message without a valid signature.
     */
    public function testAWorkerAcceptsACommandThatRunNowQueued(): void
    {
        $downloads = $this->createMock(EpisodeDownloadManager::class);
        $downloads->expects($this->once())->method('checkNewEpisodes')->willReturn([]);
        static::getContainer()->set(EpisodeDownloadManager::class, $downloads);
        $detail = 'anime:check-new-episodes';
        self::runNow(self::task(RunCommandMessage::class, $detail));

        self::consumeQueuedMessages('library_async');

        $this->assertSame('succeeded', self::task(RunCommandMessage::class, $detail)->lastRun?->status);
    }

    public function testACacheThatCannotBeWrittenDoesNotStopTheWorker(): void
    {
        $recorder = new ScheduledRunRecorder(new FilesystemAdapter(directory: '/dev/null/missing'), static::getContainer()->get('clock'));
        $stamp = new ScheduledStamp(new MessageContext('default', 'a1b2c3d4', new CronExpressionTrigger(), self::time('14:00')));

        $recorder->onMessageReceived(new WorkerMessageReceivedEvent(new Envelope(new \stdClass(), [$stamp]), 'core_async'));

        $this->assertNull($recorder->getLastRun('default', 'a1b2c3d4'));
    }
}
