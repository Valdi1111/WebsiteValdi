<?php

namespace App\Tests\MangaBundle\Service\Live;

use App\MangaBundle\Service\CoverProgress;
use App\MangaBundle\Service\Live\LivePublisher;
use App\MangaBundle\Service\MetadataRefreshProgress;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * What the open pages are told: private updates, the operations on the topic of the admins, how often, and a hub that
 * fails.
 */
class LivePublisherTest extends TestCase
{
    private const string CHANGES = 'https://manga.valdi.ovh/changes';
    private const string OPERATIONS = 'https://manga.valdi.ovh/operations';

    /** @var list<Update> */
    private array $updates = [];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    public function testTheCoversAreForEveryReader(): void
    {
        $this->publisher()->covers([5, 7]);

        $this->assertSame([self::CHANGES], $this->updates[0]->getTopics());
        $this->assertTrue($this->updates[0]->isPrivate());
        $this->assertSame([['type' => 'covers', 'series' => [5, 7]]], $this->data());
    }

    public function testAnOperationIsForTheAdmins(): void
    {
        $scan = new ScanProgress(new ArrayAdapter(), $this->publisher())->of(MangaFixture::library(9))->queue();

        $this->assertSame([self::OPERATIONS], $this->updates[0]->getTopics(), 'It has the names of the files');
        $this->assertTrue($this->updates[0]->isPrivate());
        $this->assertSame([['type' => 'operation', 'key' => 'scan.9', 'operation' => $scan]], $this->data());
    }

    public function testTheStepsAreToldNowAndThen(): void
    {
        $progress = new CoverProgress(new ArrayAdapter(), $this->publisher());
        $run = $progress->start();
        foreach ([1, 2, 3] as $processed) {
            $progress->save(['processed' => $processed] + $run);
        }
        $this->clock->sleep(2);
        $progress->save(['processed' => 4] + $run);
        $progress->save(['status' => 'completed', 'processed' => 5] + $run);

        $this->assertSame(
            [['queued', 0], ['running', 0], ['running', 4], ['completed', 5]],
            array_map(static fn (array $data): array => [$data['operation']['status'], $data['operation']['processed']], $this->data()),
            'The start and the end always',
        );
    }

    public function testTheOperationsOfTwoLibrariesDoNotHideEachOther(): void
    {
        $progress = new ScanProgress(new ArrayAdapter(), $this->publisher());
        foreach ([1, 2] as $id) {
            $of = $progress->of(MangaFixture::library($id));
            $this->clock->sleep(2);
            $of->save(['processed' => 1] + $of->start());
        }

        $this->assertSame(['scan.1', 'scan.1', 'scan.2', 'scan.2'], array_column($this->data(), 'key'));
    }

    public function testTheWorkOfARefreshStaysOnTheServer(): void
    {
        $progress = new MetadataRefreshProgress(new ArrayAdapter(), new LockFactory(new InMemoryStore()), $this->publisher())->of(MangaFixture::library());
        $run = $progress->save(['work' => [['series' => 1, 'parts' => [], 'replace_locked' => false]]] + $progress->queue());

        $this->assertArrayNotHasKey('work', $this->data()[0]['operation']);
        $this->assertCount(1, $progress->get()['work'] ?? []);
        $this->assertSame($run['id'], $this->data()[0]['operation']['id']);
    }

    public function testAHubThatFailsDoesNotStopTheOperation(): void
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willThrowException(new \RuntimeException('Failed to send an update.'));
        $logger = new BufferingLogger();
        $publisher = new LivePublisher($hub, $this->clock, $logger);

        $publisher->covers([1]);
        $run = new CoverProgress($cache = new ArrayAdapter(), $publisher)->queue();

        $this->assertSame($run, new CoverProgress($cache)->get());
        $this->assertSame(['warning', 'warning'], array_column($logger->cleanLogs(), 0));
    }

    private function publisher(): LivePublisher
    {
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->updates[] = $update;

            return 'urn:uuid:test';
        });

        return new LivePublisher($hub, $this->clock, new NullLogger());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function data(): array
    {
        return array_map(static fn (Update $update): array => json_decode($update->getData(), true, flags: JSON_THROW_ON_ERROR), $this->updates);
    }
}
