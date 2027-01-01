<?php

namespace App\Tests\PerfectworldBundle\Catalog;

use App\PerfectworldBundle\Message\Batch\NteCatalogUpdateMessage;
use App\PerfectworldBundle\MessageHandler\Batch\NteCatalogUpdateHandler;
use App\PerfectworldBundle\Scheduler\ScheduleProvider;
use App\PerfectworldBundle\Service\Catalog\NteCatalog;
use App\PerfectworldBundle\Service\Catalog\NteCatalogBackfiller;
use App\PerfectworldBundle\Service\Catalog\NteCatalogBuilder;
use App\PerfectworldBundle\Service\Catalog\NteCatalogUpdater;
use App\PerfectworldBundle\Repository\PerfectworldPullRepository;
use Doctrine\ORM\EntityManagerInterface;
use App\PerfectworldBundle\Service\Pull\ManualPullService;
use App\Tests\GamesBundle\Fixtures\RecordingPullImageWarmup;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;

/**
 * The daily catalog update runs on the perfectworld schedule and transport, like the other providers' tasks.
 * A broken datamine throws for the transport retry, a datamine of another region ends the run quietly.
 */
class NteCatalogScheduleTest extends TestCase
{
    private const string PREVIOUS_SHA = 'ffffffffffffffffffffffffffffffffffffffff';

    private RecordingPullImageWarmup $images;

    public function testCatalogUpdateIsRedispatchedToThePerfectworldTransport(): void
    {
        $schedule = (new ScheduleProvider(new ParameterBag([
            'perfectworld.tasks' => [
                'catalog_update' => ['enabled' => true, 'message_class' => NteCatalogUpdateMessage::class, 'cron' => '0 6 * * *', 'regional' => false],
            ],
            'perfectworld.timezones' => [],
        ])))->getSchedule();

        $recurringMessages = $schedule->getRecurringMessages();
        $this->assertCount(1, $recurringMessages);

        $context = new MessageContext('perfectworld', $recurringMessages[0]->getId(), $recurringMessages[0]->getTrigger(), new \DateTimeImmutable());
        $messages = iterator_to_array($recurringMessages[0]->getMessages($context), false);
        $this->assertInstanceOf(RedispatchMessage::class, $messages[0]);
        $this->assertSame('perfectworld', $messages[0]->transportNames);
        $this->assertInstanceOf(NteCatalogUpdateMessage::class, $messages[0]->envelope);
    }

    public function testHandlerRebuildsTheCatalog(): void
    {
        $catalog = new NteCatalog(new ArrayAdapter());
        $repository = $this->createStub(PerfectworldPullRepository::class);
        $repository->method('findBy')->willReturn([]);

        (new NteCatalogUpdateHandler($this->createUpdater(new NteAssetsFixture(), $catalog, $repository)))(new NteCatalogUpdateMessage());

        $this->assertSame(NteAssetsFixture::SHA, $catalog->getSha());
        $this->assertSame(['nte'], $this->images->started, 'The images of the new items');
    }

    public function testAbortedScheduledUpdateThrowsForTheTransportRetry(): void
    {
        $catalog = $this->createPreviousCatalog();
        $logs = [];
        $updater = $this->createUpdater(new NteAssetsFixture(['DataTable/Character/DT_Character.json' => null]), $catalog, logs: $logs);

        try {
            (new NteCatalogUpdateHandler($updater))(new NteCatalogUpdateMessage());
            $this->fail('A broken datamine must throw, so the transport retries it.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('previous catalog kept', $e->getMessage());
            $this->assertStringContainsString('DT_Character.json is missing or empty', $e->getMessage());
        }

        $this->assertSame(self::PREVIOUS_SHA, $catalog->getSha());
        $this->assertSame([LogLevel::ERROR], array_column($logs, 'level'));
        $this->assertSame([], $this->images->started);
    }

    /**
     * NTE_Assets alternates between CN and Global datamines: a CN README ends the run with a warning, without a retry
     * or a failed message, and the previous catalog stays in use.
     */
    public function testNotGlobalDatamineEndsTheScheduledUpdateQuietly(): void
    {
        $catalog = $this->createPreviousCatalog();
        $logs = [];
        $fixture = new NteAssetsFixture(['README.md' => "# NTE_Assets\n\n> Version: 1.5.8 (CN)\n"]);
        $repository = $this->createMock(PerfectworldPullRepository::class);
        $repository->expects($this->never())->method('findBy');

        (new NteCatalogUpdateHandler($this->createUpdater($fixture, $catalog, $repository, $logs)))(new NteCatalogUpdateMessage());

        $this->assertSame(self::PREVIOUS_SHA, $catalog->getSha());
        $this->assertSame(['README.md'], $fixture->requestedRawPaths());
        $this->assertSame(['nte'], $this->images->started, 'The prizes pulled meanwhile need their images');
        $this->assertCount(1, $logs);
        $this->assertSame(LogLevel::WARNING, $logs[0]['level']);
        $this->assertStringContainsString('not a Global datamine', $logs[0]['message']);
        $this->assertSame(['sha' => NteAssetsFixture::SHA, 'version' => '1.5.8', 'region' => 'CN'], array_intersect_key($logs[0]['context'], array_flip(['sha', 'version', 'region'])));
    }

    private function createPreviousCatalog(): NteCatalog
    {
        $catalog = new NteCatalog(new ArrayAdapter());
        $catalog->save([
            'sha' => self::PREVIOUS_SHA,
            'version' => '1.5.4',
            'items' => ['1042' => ['id' => '1042', 'name' => 'Blackbird', 'rank' => 'S', 'type' => 'character', 'icon_path' => null]],
        ]);

        return $catalog;
    }

    /**
     * @param list<array{level: string, message: string, context: array<string, mixed>}> $logs filled with the updater logs
     */
    private function createUpdater(NteAssetsFixture $fixture, NteCatalog $catalog, ?PerfectworldPullRepository $repository = null, array &$logs = []): NteCatalogUpdater
    {
        $logger = new class($logs) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string, context: array<string, mixed>}> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logs[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        return new NteCatalogUpdater(
            new NteCatalogBuilder($fixture->client(), $catalog, (new NteIrminsulFixture())->irminsulClient(), NteIrminsulFixture::normalizer(), new NullLogger()),
            $catalog,
            new NteCatalogBackfiller($catalog, $repository ?? $this->createStub(PerfectworldPullRepository::class), $this->createStub(EntityManagerInterface::class), $this->createStub(ManualPullService::class), new LockFactory(new InMemoryStore()), new ServiceLocator([]), new NullLogger()),
            $logger,
            $this->images = new RecordingPullImageWarmup(),
        );
    }
}
