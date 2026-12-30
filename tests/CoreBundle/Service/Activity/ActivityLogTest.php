<?php

namespace App\Tests\CoreBundle\Service\Activity;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * What the panel shows and in which order, how long, the runs that were interrupted, and the details.
 */
class ActivityLogTest extends TestCase
{
    private MockClock $clock;
    private ActivityLog $log;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-30 05:00:00');
        $this->log = new ActivityLog(new ArrayAdapter(), new LockFactory(new InMemoryStore()), $this->clock);
    }

    public function testTheActiveOnesComeFirst(): void
    {
        $this->save('ended first', 'completed', 'a');
        $this->save('waits', 'queued', 'b');
        $this->save('ended last', 'failed', 'c');
        $this->save('runs', 'running', 'd');
        $this->clock->sleep(1);
        $this->save('waits', 'running', 'b');

        $this->assertSame(['waits', 'runs', 'ended last', 'ended first'], $this->ids(), 'In the order they were queued, and from the last one that ended');
        $this->assertSame([], $this->log->find(ActivitySite::Books));
    }

    public function testTheLastOnesThatEndedForADay(): void
    {
        foreach (range(1, 12) as $i) {
            $this->clock->sleep(60);
            $this->save("run $i", 'completed', "scan.$i");
        }
        $this->save('other', 'running', 'covers', 2 * 86400);

        $this->assertSame(['other', 'run 12', 'run 11', 'run 10', 'run 9', 'run 8', 'run 7', 'run 6', 'run 5', 'run 4', 'run 3'], $this->ids());

        $this->clock->sleep(86400 - 60);
        $this->assertSame(['other', 'run 12'], $this->ids());
    }

    public function testARunThatNobodySavesAnyMoreWasInterrupted(): void
    {
        $this->save('killed', 'running', 'a', 600);
        $this->clock->sleep(599);
        $this->assertSame(['running'], $this->statuses());

        $this->clock->sleep(1);
        [$row] = $this->log->find(ActivitySite::Manga);
        $this->assertSame(['interrupted', '2026-12-30T05:00:00'], [$row['status'], substr((string) $row['ended_at'], 0, 19)], 'When it was seen last');

        $this->save('killed', 'running', 'a', 600);
        $this->assertSame(['running'], $this->statuses(), 'It was only slow');
    }

    public function testAnotherRunOfTheSameOperation(): void
    {
        $this->save('killed', 'running', 'scan.1');
        $this->save('of another library', 'running', 'scan.2');
        $this->save('new', 'queued', 'scan.1');

        $this->assertSame(['of another library' => 'running', 'new' => 'queued', 'killed' => 'interrupted'], array_combine($this->ids(), $this->statuses()));
    }

    /**
     * As a conversion of many files, after each of which the covers have a run of their own.
     */
    public function testOnlyTheLastRunOfAnOperationThatEnded(): void
    {
        $this->save('night', 'failed', 'scan.1');
        foreach (range(1, 12) as $i) {
            $this->clock->sleep(60);
            $this->save("covers $i", 'running', 'covers');
            $this->save("covers $i", 'completed', 'covers');
        }
        $this->assertSame(['covers 12', 'night'], $this->ids());

        $this->save('covers 13', 'running', 'covers');
        $this->assertSame(['covers 13', 'covers 12', 'night'], $this->ids(), 'The one before stays until it is over');
    }

    public function testTheDetailsAreShortened(): void
    {
        $lines = static fn (int $count): array => array_map(static fn (int $i): array => ['text' => "Line $i", 'link' => null], range(1, $count));
        $this->save('a', 'completed', 'a', groups: [['title' => 'Errors', 'items' => $lines(250)], ['title' => 'Others', 'items' => $lines(100)]]);

        [$errors, $others] = $this->log->details(ActivitySite::Manga, 'a');

        $this->assertCount(100, $errors['items']);
        $this->assertSame(['Line 99', 'and 151 more'], array_column(array_slice($errors['items'], -2), 'text'));
        $this->assertSame($lines(100), $others['items']);
        $this->assertNull($this->log->details(ActivitySite::Books, 'a'), 'Each site has its admins');
        $this->assertNull($this->log->details(ActivitySite::Manga, 'b'));
    }

    public function testALibraryThatIsDeleted(): void
    {
        $this->save('of 1', 'queued', 'scan.1', library: 1);
        $this->save('of 2', 'completed', 'scan.2', library: 2);
        $this->save('of every library', 'completed', 'covers');

        $this->log->forgetLibrary(ActivitySite::Manga, 1);
        $this->assertSame(['of every library', 'of 2'], $this->ids());

        // The worker was at work on it
        $this->save('of 1', 'running', 'scan.1', library: 1);
        $this->save('of 2', 'running', 'scan.2', library: 2);
        $this->assertSame(['of 2', 'of every library'], $this->ids());
    }

    public function testARunThatWaitsIsStoppedAtOnce(): void
    {
        $this->save('copy', 'queued', 'files.1', canStop: true);
        $this->save('other', 'queued', 'files.2', canStop: true);
        $this->clock->sleep(60);

        $this->assertTrue($this->log->stop(ActivitySite::Manga, 'copy'));

        $this->assertSame(['other' => 'queued', 'copy' => 'stopped'], array_combine($this->ids(), $this->statuses()));
        $this->assertSame('05:01', substr((string) $this->log->find(ActivitySite::Manga)[1]['ended_at'], 11, 5));
        $this->assertTrue($this->log->isStopping(ActivitySite::Manga, 'copy'), 'The worker does not begin it');
        $this->assertFalse($this->log->isStopping(ActivitySite::Manga, 'other'));
        $this->assertFalse($this->log->stop(ActivitySite::Manga, 'copy'), 'It is over');
    }

    public function testTheWorkerStopsARunThatGoesOn(): void
    {
        $this->save('copy', 'running', 'files.1', canStop: true);

        $this->assertTrue($this->log->stop(ActivitySite::Manga, 'copy'));

        $this->assertSame(['running'], $this->statuses(), 'Until the worker sees it');
        $this->assertTrue($this->log->isStopping(ActivitySite::Manga, 'copy'));
        $this->save('copy', 'stopped', 'files.1', canStop: true);
        $this->assertSame(['stopped'], $this->statuses());
    }

    public function testWhatCannotBeStopped(): void
    {
        $this->save('scan', 'running', 'scan.1');
        $this->save('copied', 'completed', 'files.1', canStop: true);

        foreach (['scan', 'copied', 'unknown'] as $id) {
            $this->assertFalse($this->log->stop(ActivitySite::Manga, $id), $id);
            $this->assertFalse($this->log->isStopping(ActivitySite::Manga, $id), $id);
        }
        $this->save('copy', 'running', 'files.2', canStop: true);
        $this->assertFalse($this->log->stop(ActivitySite::Videos, 'copy'), 'Each site has its admins');
    }

    /**
     * @param list<array{title: string, items: list<array{text: string, link: ?string}>}> $groups
     */
    private function save(string $id, string $status, string $key, int $ttl = 86400, array $groups = [], ?int $library = null, bool $canStop = false): void
    {
        $now = $this->clock->now()->format(\DATE_ATOM);
        $this->log->save(ActivitySite::Manga, [
            'id' => $id,
            'key' => $key,
            'title' => 'Scan',
            'library' => $library === null ? null : ['id' => $library, 'name' => 'Manga'],
            'link' => null,
            'pages' => [],
            'can_stop' => $canStop,
            'status' => $status,
            'processed' => 0,
            'total' => null,
            'in_bytes' => false,
            'errors_count' => 0,
            'error' => null,
            'result' => null,
            'has_details' => $groups !== [],
            'queued_at' => $now,
            'started_at' => $now,
            'ended_at' => in_array($status, ['queued', 'running'], true) ? null : $now,
        ], $groups, $ttl);
    }

    /**
     * @return list<string>
     */
    private function ids(): array
    {
        return array_column($this->log->find(ActivitySite::Manga), 'id');
    }

    /**
     * @return list<string>
     */
    private function statuses(): array
    {
        return array_column($this->log->find(ActivitySite::Manga), 'status');
    }
}
