<?php

namespace App\Tests\CoreBundle\Service\Activity;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\Activity\OperationProgress;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * A run from the queue to its end: its state in the cache, its times, what the panel gets of it and how often, and a hub
 * or a log that fails.
 */
class OperationProgressTest extends TestCase
{
    use ClockSensitiveTrait;

    /** @var list<Update> */
    private array $updates = [];
    private ArrayAdapter $cache;
    private ActivityLog $log;

    protected function setUp(): void
    {
        self::mockTime('2026-12-30 05:00:00');
        $this->cache = new ArrayAdapter();
        $this->log = new ActivityLog(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new Clock());
    }

    public function testTheTimesOfARun(): void
    {
        $progress = $this->operation($this->publisher());
        $this->assertSame([null, false], [$progress->get(), $progress->isActive()]);

        $queued = $progress->queue();
        $this->assertSame(['05:00', null, null], self::times($queued));
        $this->assertTrue($progress->isActive());

        Clock::get()->sleep(60);
        $run = $progress->start();
        $this->assertSame([$queued['id'], 'running'], [$run['id'], $run['status']], 'The one that was waiting');
        Clock::get()->sleep(60);
        // The worker does something else in between
        $progress->save(['status' => 'queued', 'processed' => 3] + $run);
        Clock::get()->sleep(60);
        $run = $progress->start();
        $this->assertSame([$queued['id'], 3], [$run['id'], $run['processed']]);
        Clock::get()->sleep(60);
        $end = $progress->save(['status' => 'completed'] + $run);

        $this->assertSame(['05:00', '05:01', '05:04'], self::times($end));
        $this->assertSame([$end, false], [$progress->get(), $progress->isActive()]);
        $this->assertNotSame($queued['id'], $progress->start()['id'], 'Another run, that nobody queued');
    }

    public function testARunQueuedByTheVersionBefore(): void
    {
        $this->cache->save($this->cache->getItem('export')->set(['id' => 'a', 'status' => 'queued', 'processed' => 0, 'errors' => []]));

        $this->assertSame(['05:00', '05:00', null], self::times($this->operation($this->publisher())->start()));
        $this->assertSame(['running'], array_column($this->log->find(ActivitySite::Books), 'status'));
    }

    public function testWhatThePanelGets(): void
    {
        $progress = $this->operation($this->publisher());
        $run = $progress->start();
        $progress->save(['status' => 'completed', 'processed' => 2, 'errors' => ['No room on the disk.'], 'secret' => 'x'] + $run);

        $row = [
            'id' => $run['id'],
            'key' => 'books.export',
            'title' => 'Export',
            'library' => null,
            'link' => null,
            'pages' => [],
            'can_stop' => false,
            'status' => 'completed',
            'processed' => 2,
            'total' => null,
            'in_bytes' => false,
            'errors_count' => 1,
            'error' => null,
            'result' => '2 exported',
            'has_details' => true,
            'queued_at' => $run['queued_at'],
            'started_at' => $run['started_at'],
            'ended_at' => $run['started_at'],
        ];
        $this->assertSame([$row], $this->log->find(ActivitySite::Books));
        $this->assertSame([['title' => 'Errors', 'items' => [['text' => 'No room on the disk.', 'link' => null]]]], $this->log->details(ActivitySite::Books, $run['id']), 'Not the group without items');

        $update = array_last($this->updates);
        $this->assertSame(['https://books.valdi.ovh/operations'], $update->getTopics());
        $this->assertTrue($update->isPrivate());
        $this->assertSame(['type' => 'activity', 'activity' => $row], json_decode($update->getData(), true));
    }

    public function testTheResultAndTheDetailsAreForTheEnd(): void
    {
        $progress = $this->operation($this->publisher());
        $run = $progress->start();
        Clock::get()->sleep(2);
        $progress->save(['processed' => 2, 'errors' => ['No room on the disk.']] + $run);
        [$row] = $this->log->find(ActivitySite::Books);
        $this->assertSame(['running', 1, null, false], [$row['status'], $row['errors_count'], $row['result'], $row['has_details']]);

        $progress->save(['status' => 'failed', 'error' => 'The disk is not there.'] + $run);
        [$row] = $this->log->find(ActivitySite::Books);
        $this->assertSame(['failed', 'The disk is not there.', null], [$row['status'], $row['error'], $row['result']], 'It did nothing');
    }

    public function testTheOpenPagesAreToldTheStepsNowAndThen(): void
    {
        $progress = $this->operation($this->publisher());
        $run = $progress->start();
        foreach ([1, 2, 3] as $processed) {
            $progress->save(['processed' => $processed] + $run);
        }
        $this->assertSame([3, 3], [$progress->get()['processed'], $this->log->find(ActivitySite::Books)[0]['processed']], 'Who asks for them always gets the last one');
        Clock::get()->sleep(2);
        $progress->save(['processed' => 4] + $run);
        $progress->save(['status' => 'completed', 'processed' => 5] + $run);

        $this->assertSame(
            [['queued', 0], ['running', 0], ['running', 4], ['completed', 5]],
            array_map(static function (Update $update): array {
                $activity = json_decode($update->getData(), true)['activity'];

                return [$activity['status'], $activity['processed']];
            }, $this->updates),
            'The start and the end always',
        );
    }

    public function testTwoOperationsDoNotHideEachOther(): void
    {
        $publisher = $this->publisher();
        foreach (['export', 'import'] as $key) {
            $progress = $this->operation($publisher, $key);
            $run = $progress->start();
            Clock::get()->sleep(2);
            $progress->save(['processed' => 1] + $run);
        }

        $this->assertSame(
            ['books.export', 'books.export', 'books.export', 'books.import', 'books.import', 'books.import'],
            array_map(static fn (Update $update): string => json_decode($update->getData(), true)['activity']['key'], $this->updates),
        );
    }

    public function testAKilledWorkerIsSeenInThePanel(): void
    {
        $this->operation($this->publisher())->start();

        Clock::get()->sleep(599);
        $this->assertSame('running', $this->log->find(ActivitySite::Books)[0]['status']);
        Clock::get()->sleep(1);
        $this->assertSame('interrupted', $this->log->find(ActivitySite::Books)[0]['status']);
    }

    public function testAHubThatFailsDoesNotStopTheOperation(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willThrowException(new \RuntimeException('Failed to send an update.'));

        $run = $this->operation($this->publisher($hub, $logger = new BufferingLogger()))->queue();

        $this->assertSame($run, $this->operation(null)->get());
        $this->assertCount(1, $this->log->find(ActivitySite::Books));
        $this->assertSame(['warning'], array_column($logger->cleanLogs(), 0));
    }

    public function testALogThatFailsDoesNotStopTheOperation(): void
    {
        $this->log = $this->createStub(ActivityLog::class);
        $this->log->method('save')->willThrowException(new \RuntimeException('No room on the disk.'));

        $run = $this->operation($this->publisher(logger: $logger = new BufferingLogger()))->queue();

        $this->assertSame($run, $this->operation(null)->get());
        $this->assertCount(1, $this->updates, 'The open pages are told');
        $this->assertSame(['warning'], array_column($logger->cleanLogs(), 0));
    }

    /**
     * An operation of the books that cannot know how much there is to do.
     */
    private function operation(?ActivityPublisher $publisher, string $key = 'export'): OperationProgress
    {
        return new class($this->cache, $publisher, $key) extends OperationProgress {
            public function __construct(CacheItemPoolInterface $cache, ?ActivityPublisher $publisher, string $key)
            {
                parent::__construct($cache, $publisher);
                $this->key = $key;
            }

            protected function blank(): array
            {
                return ['processed' => 0, 'errors' => []];
            }

            protected function site(): ActivitySite
            {
                return ActivitySite::Books;
            }

            protected function title(): string
            {
                return 'Export';
            }

            protected function result(array $run): string
            {
                return $run['processed'] . ' exported';
            }

            protected function details(array $run): array
            {
                return [
                    ['title' => 'Skipped', 'items' => []],
                    ['title' => 'Errors', 'items' => array_map(static fn (string $error): array => ['text' => $error, 'link' => null], $run['errors'])],
                ];
            }
        };
    }

    private function publisher(?HubInterface $hub = null, LoggerInterface $logger = new NullLogger()): ActivityPublisher
    {
        if ($hub === null) {
            $hub = $this->createStub(HubInterface::class);
            $hub->method('publish')->willReturnCallback(function (Update $update): string {
                $this->updates[] = $update;

                return 'urn:uuid:test';
            });
        }

        return new ActivityPublisher($this->log, $hub, new Clock(), $logger);
    }

    /**
     * @param array<string, mixed> $run
     *
     * @return list<?string> when it was queued, started and ended
     */
    private static function times(array $run): array
    {
        return array_map(static fn (?string $time): ?string => $time === null ? null : substr($time, 11, 5), [$run['queued_at'], $run['started_at'], $run['ended_at']]);
    }
}
