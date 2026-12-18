<?php

namespace App\Tests\KurogamesBundle\MessageHandler;

use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesRecordExpiredException;
use App\KurogamesBundle\Exception\KurogamesUnavailableException;
use App\KurogamesBundle\Message\Profile\ImportConveneRecordsMessage;
use App\KurogamesBundle\MessageHandler\Profile\ImportConveneRecordsHandler;
use App\KurogamesBundle\Model\ConveneUrl;
use App\KurogamesBundle\Model\Pull\ConveneMergeResult;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Pull\ConveneUrlImportService;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use App\KurogamesBundle\Service\Pull\WwConveneBanners;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The chain of the convene URL import: one banner type per message, the next one queued with a jitter, an expired
 * link closing the operation, lock contention queueing the same type again. The URL waits next to the operation:
 * no message carries it, and the handler never throws, so the record id cannot reach the failure transport.
 */
#[AllowMockObjectsWithoutExpectations]
class ImportConveneRecordsHandlerTest extends TestCase
{
    private const string RECORD_ID = 'abcdef0123456789abcdef0123456789';
    private const string URL = 'https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=6eb2a235b30d05efd77bedb5cf60999e&player_id=600000001&lang=en&gacha_id=100090&gacha_type=1&svr_area=global&record_id='.self::RECORD_ID.'&resources_id=2201774cb7cb97d55e18c6a1e4d166ce&platform=PC';
    private const int PROFILE_ID = 7;

    private PullOperationTracker $tracker;
    private ArrayAdapter $cache;
    /** @var list<array{message: ImportConveneRecordsMessage, delay: ?int}> */
    private array $dispatched = [];
    /** @var list<int> Card pool types asked to the import service */
    private array $imported = [];
    /** @var list<string> */
    private array $logs = [];
    /** @var list<string> Payloads published on Mercure */
    private array $published = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (\Symfony\Component\Mercure\Update $update): string {
            $this->published[] = $update->getData();

            return 'id';
        });
        $this->tracker = new PullOperationTracker($this->cache, $hub, 'games.test');
    }

    /**
     * @param (callable(int): ConveneMergeResult)|null $import Outcome of the import of a card pool type
     */
    private function createHandler(?callable $import = null, bool $profileExists = true, ?PullOperationTracker $tracker = null, ?\Throwable $repositoryFailure = null, bool $queueDown = false): ImportConveneRecordsHandler
    {
        $profile = (new KurogamesGameProfile())->setGameUid('600000001')->setRegion('Europe');
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, self::PROFILE_ID);
        $repository = $this->createMock(KurogamesGameProfileRepository::class);
        if (null !== $repositoryFailure) {
            $repository->method('find')->willThrowException($repositoryFailure);
        } else {
            $repository->method('find')->willReturn($profileExists ? $profile : null);
        }

        $service = $this->createMock(ConveneUrlImportService::class);
        $service->method('importType')->willReturnCallback(function (KurogamesGameProfile $profile, ConveneUrl $url, int $type) use ($import): ConveneMergeResult {
            $this->imported[] = $type;
            $this->assertSame(self::RECORD_ID, $url->recordId);

            return null !== $import ? $import($type) : new ConveneMergeResult(imported: 2, skipped: 1);
        });

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []) use ($queueDown): Envelope {
            if ($queueDown) {
                throw new \RuntimeException('Queue down '.self::URL);
            }
            $delay = null;
            foreach ($stamps as $stamp) {
                if ($stamp instanceof DelayStamp) {
                    $delay = $stamp->getDelay();
                }
            }
            $this->dispatched[] = ['message' => $message, 'delay' => $delay];

            return new Envelope($message);
        });

        $logger = new class($this->logs) extends \Psr\Log\AbstractLogger {
            /**
             * @param list<string> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = $message.' '.json_encode($context);
            }
        };

        return new ImportConveneRecordsHandler($repository, $service, $tracker ?? $this->tracker, $bus, $logger);
    }

    private function startOperation(): string
    {
        $operationId = (string) $this->tracker->startSyncOperation(self::PROFILE_ID, 1, PullOperationKind::POWERSHELL_IMPORT, WwConveneBanners::getNamesByKey())['id'];
        $this->tracker->storeConveneUrl($operationId, self::URL);

        return $operationId;
    }

    private static function message(string $operationId, int $type, int $lockAttempt = 0, int $expiredAttempt = 0): ImportConveneRecordsMessage
    {
        return new ImportConveneRecordsMessage($operationId, self::PROFILE_ID, $type, $lockAttempt, $expiredAttempt);
    }

    private function assertNothingLeaksTheRecordId(string $operationId): void
    {
        $this->assertStringNotContainsString(self::RECORD_ID, json_encode($this->tracker->getOperation($operationId), \JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString(self::RECORD_ID, implode("\n", $this->logs));
        $this->assertStringNotContainsString(self::RECORD_ID, implode("\n", $this->published));
        foreach ($this->dispatched as $dispatched) {
            // What the transport stores, and what the failure transport would keep
            $this->assertStringNotContainsString(self::RECORD_ID, serialize($dispatched['message']));
            $this->assertStringNotContainsString('aki-gm-resources', serialize($dispatched['message']));
        }
    }

    public function testImportsTheTypeThenQueuesTheNextOneWithAJitter(): void
    {
        $operationId = $this->startOperation();

        $this->createHandler()(self::message($operationId, 1));

        $this->assertSame([1], $this->imported);
        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('running', $operation['status']);
        $this->assertSame('completed', $operation['banners']['1']['status']);
        $this->assertSame(2, $operation['banners']['1']['imported']);
        $this->assertSame('queued', $operation['banners']['2']['status']);

        $this->assertCount(1, $this->dispatched);
        $next = $this->dispatched[0]['message'];
        $this->assertSame([$operationId, self::PROFILE_ID, 2, 0, 0], [$next->getOperationId(), $next->getGameProfileId(), $next->getCardPoolType(), $next->getLockAttempt(), $next->getExpiredAttempt()]);
        $this->assertSame(self::URL, $this->tracker->getConveneUrl($operationId), 'The URL waits next to the operation');
        $this->assertGreaterThanOrEqual(1500, $this->dispatched[0]['delay']);
        $this->assertLessThanOrEqual(2500, $this->dispatched[0]['delay']);
        $this->assertNothingLeaksTheRecordId($operationId);
    }

    public function testTheWholeChainCompletesTheOperation(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler();

        $message = self::message($operationId, 1);
        for ($guard = 0; $guard < 20 && null !== $message; ++$guard) {
            $this->dispatched = [];
            $handler($message);
            $message = $this->dispatched[0]['message'] ?? null;
        }

        $this->assertSame(range(1, 13), $this->imported);
        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('completed', $operation['status']);
        $this->assertSame(100, $operation['percent']);
        $this->assertSame(26, $operation['imported']);
        $this->assertCount(13, $operation['banners']);
        $this->assertNull($this->tracker->getConveneUrl($operationId), 'The URL is dropped with the last type');
    }

    public function testAnExpiredLinkOnTheFirstTypeClosesTheOperationAtOnce(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler(static fn (): ConveneMergeResult => throw new KurogamesRecordExpiredException());

        $handler(self::message($operationId, 1));

        $this->assertSame([1], $this->imported);
        $this->assertSame([], $this->dispatched, 'No other type is asked once the link has expired');
        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('failed', $operation['status']);
        $this->assertSame('The Convene link has expired (it lasts about an hour): open the Convene History in game again and copy the new link.', $operation['error']);
        $this->assertSame('failed', $operation['banners']['13']['status']);
        $this->assertNull($this->tracker->getConveneUrl($operationId), 'A closed operation keeps no URL');
        $this->assertNothingLeaksTheRecordId($operationId);
    }

    /**
     * "code -1" is also what the API answers to a passing failure: after a successful type the same type is asked
     * once more, and only a second -1 ends the import as expired.
     */
    public function testCodeMinusOneAfterASuccessfulTypeIsAskedOnceMoreThenExpires(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler(static fn (int $type): ConveneMergeResult => 2 === $type ? throw new KurogamesRecordExpiredException() : new ConveneMergeResult(imported: 5));

        $handler(self::message($operationId, 1));
        $this->dispatched = [];
        $handler(self::message($operationId, 2));

        $this->assertCount(1, $this->dispatched);
        $retry = $this->dispatched[0]['message'];
        $this->assertSame([2, 0, 1], [$retry->getCardPoolType(), $retry->getLockAttempt(), $retry->getExpiredAttempt()]);
        $this->assertSame(ImportConveneRecordsHandler::EXPIRED_RETRY_DELAY_MS, $this->dispatched[0]['delay']);
        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('running', $operation['status']);
        $this->assertSame('queued', $operation['banners']['2']['status']);

        // Still -1: the link has expired
        $this->dispatched = [];
        $handler($retry);

        $this->assertSame([], $this->dispatched);
        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('failed', $operation['status']);
        $this->assertSame(ImportConveneRecordsHandler::EXPIRED_MESSAGE, $operation['error']);
        $this->assertSame('completed', $operation['banners']['1']['status'], 'The banners already imported stay imported');
        $this->assertSame('failed', $operation['banners']['2']['status']);
        $this->assertSame('failed', $operation['banners']['13']['status']);
        $this->assertNull($this->tracker->getConveneUrl($operationId));

        // A message of the closed operation still in the queue neither reaches Kuro nor reopens it
        $handler(self::message($operationId, 3));
        $this->assertSame([1, 2, 2], $this->imported);
        $this->assertSame('failed', $this->tracker->getOperation($operationId)['status']);
        $this->assertNothingLeaksTheRecordId($operationId);
    }

    public function testCodeMinusOneThatPassesLetsTheChainGoOn(): void
    {
        $operationId = $this->startOperation();
        $calls = 0;
        $handler = $this->createHandler(static function (int $type) use (&$calls): ConveneMergeResult {
            return 2 === $type && 1 === ++$calls ? throw new KurogamesRecordExpiredException() : new ConveneMergeResult(imported: 5);
        });

        $handler(self::message($operationId, 1));
        $this->dispatched = [];
        $handler(self::message($operationId, 2));
        $retry = $this->dispatched[0]['message'];
        $this->dispatched = [];
        $handler($retry);

        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('running', $operation['status']);
        $this->assertSame('completed', $operation['banners']['2']['status']);
        $this->assertSame([3, 0], [$this->dispatched[0]['message']->getCardPoolType(), $this->dispatched[0]['message']->getExpiredAttempt()]);
    }

    /**
     * A type delivered twice must not end the chain: the duplicate imports nothing but still queues the next type.
     */
    public function testATypeAlreadyCompletedStillPassesTheChainOn(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler();

        $handler(self::message($operationId, 1));
        $this->dispatched = [];
        $handler(self::message($operationId, 1));

        $this->assertSame([1], $this->imported, 'The type is not asked to Kuro again');
        $this->assertCount(1, $this->dispatched);
        $this->assertSame(2, $this->dispatched[0]['message']->getCardPoolType());
        $this->assertSame(2, $this->tracker->getOperation($operationId)['banners']['1']['imported'], 'Nothing is counted twice');
    }

    public function testAnOperationWhoseUrlIsGoneIsClosedAsExpired(): void
    {
        $operationId = $this->startOperation();
        $this->tracker->forgetConveneUrl($operationId);

        $this->createHandler()(self::message($operationId, 1));

        $this->assertSame([], $this->imported);
        $this->assertSame([], $this->dispatched);
        $this->assertSame(ImportConveneRecordsHandler::EXPIRED_MESSAGE, $this->tracker->getOperation($operationId)['error']);
    }

    /**
     * Whatever breaks (the cache of the tracker, the database, the queue), nothing is thrown: Messenger would
     * retry the message, then park it in the failure transport.
     */
    public function testNothingIsEverThrown(): void
    {
        // The database fails: the operation is closed, the class of the exception only is logged
        $operationId = $this->startOperation();
        $this->createHandler(repositoryFailure: new \RuntimeException('Connection lost while reading '.self::URL))(self::message($operationId, 1));

        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('failed', $operation['status']);
        $this->assertSame('Unexpected error during the import.', $operation['error']);
        $this->assertNull($this->tracker->getConveneUrl($operationId));
        $this->assertStringContainsString('RuntimeException', implode("\n", $this->logs));
        $this->assertNothingLeaksTheRecordId($operationId);

        // The queue refuses the next type
        $operationId = $this->startOperation();
        $this->createHandler(queueDown: true)(self::message($operationId, 1));
        $this->assertSame('The import could not be queued.', $this->tracker->getOperation($operationId)['error']);
        $this->assertNothingLeaksTheRecordId($operationId);

        // The cache fails on every call, even while closing the operation
        $broken = $this->createStub(PullOperationTracker::class);
        $broken->method('getOperation')->willThrowException(new \RuntimeException('Cache down'));
        $broken->method('failOperation')->willThrowException(new \RuntimeException('Cache down'));
        $broken->method('forgetConveneUrl')->willThrowException(new \RuntimeException('Cache down'));
        $this->createHandler(tracker: $broken)(self::message($operationId, 2));

        $this->assertSame([1], $this->imported);
    }

    public function testLockContentionQueuesTheSameTypeAgain(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler(static fn (): ConveneMergeResult => throw new PullProfileLockedException('Another pull operation is running for profile #7.'));

        $handler(self::message($operationId, 4, 2));

        $this->assertCount(1, $this->dispatched);
        $retry = $this->dispatched[0]['message'];
        $this->assertSame([4, 3], [$retry->getCardPoolType(), $retry->getLockAttempt()]);
        $this->assertSame(2000, $this->dispatched[0]['delay']);
        $this->assertSame('queued', $this->tracker->getOperation($operationId)['banners']['4']['status']);
    }

    public function testALockThatNeverFreesFailsTheBannerAndGoesOn(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler(static fn (): ConveneMergeResult => throw new PullProfileLockedException('locked'));

        $handler(self::message($operationId, 4, 30));

        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame('failed', $operation['banners']['4']['status']);
        $this->assertSame('Another pull operation is running for this profile.', $operation['banners']['4']['error']);
        $this->assertSame('running', $operation['status']);
        $this->assertSame([5, 0], [$this->dispatched[0]['message']->getCardPoolType(), $this->dispatched[0]['message']->getLockAttempt()]);
    }

    public function testAConflictOrAnOutageFailsItsBannerAndTheChainGoesOn(): void
    {
        $operationId = $this->startOperation();
        $handler = $this->createHandler(static fn (int $type): ConveneMergeResult => match ($type) {
            1 => throw new \UnexpectedValueException('The record at 2026-09-01 10:00:00 (#0) is item 1 in the imported history but item 2 in the stored one: import aborted for this banner.'),
            2 => throw new KurogamesUnavailableException('Kuro Games is unreachable.'),
            3 => throw new \RuntimeException('boom '.self::URL),
            default => new ConveneMergeResult(),
        });

        // Never rethrown: nothing of an import may be retried by the transport
        $handler(self::message($operationId, 1));
        $handler(self::message($operationId, 2));
        $handler(self::message($operationId, 3));

        $operation = $this->tracker->getOperation($operationId);
        $this->assertStringContainsString('import aborted for this banner', $operation['banners']['1']['error']);
        $this->assertSame('Kuro Games is unreachable.', $operation['banners']['2']['error']);
        $this->assertSame('Unexpected error during the import.', $operation['banners']['3']['error']);
        $this->assertSame([2, 3, 4], array_map(static fn (array $d): int => $d['message']->getCardPoolType(), $this->dispatched));
        $this->assertNothingLeaksTheRecordId($operationId);
    }

    public function testTheLastTypeEndsTheChain(): void
    {
        $operationId = $this->startOperation();

        $this->createHandler()(self::message($operationId, 13));

        $this->assertSame([13], $this->imported);
        $this->assertSame([], $this->dispatched);
    }

    public function testAMissingOperationOrProfileStopsEverything(): void
    {
        $this->createHandler()(self::message('00000000-0000-4000-8000-000000000000', 1));
        $this->assertSame([], $this->imported);
        $this->assertSame([], $this->dispatched);

        $operationId = $this->startOperation();
        $this->createHandler(profileExists: false)(self::message($operationId, 1));
        $this->assertSame([], $this->imported);
        $this->assertSame([], $this->dispatched);
        $this->assertSame('failed', $this->tracker->getOperation($operationId)['status']);
    }
}
