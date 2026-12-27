<?php

namespace App\Tests\HoyoverseBundle\Service\Diary;

use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseDiaryEntry;
use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Exception\RetrieveDiaryDataException;
use App\HoyoverseBundle\Message\Batch\SyncDiaryBatchMessage;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\MessageHandler\Batch\SyncDiaryBatchHandler;
use App\HoyoverseBundle\MessageHandler\Profile\SyncDiaryPageProfileHandler;
use App\HoyoverseBundle\Model\Diary\DiaryMonthStatus;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\RuntimeAccountData;
use App\HoyoverseBundle\Repository\HoyoverseDiaryEntryRepository;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\Diary\DiaryMonthSync;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use App\Tests\HoyoverseBundle\CookieUtilsStubTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The sync of a month with its real service and page handler, over tables and a HoYoLAB in memory. work() plays the
 * worker, with the three retries of the transport.
 */
class DiaryMonthSyncTest extends TestCase
{
    use CookieUtilsStubTrait;

    private const GameDiaryCurrency CURRENCY = GameDiaryCurrency::PRIMOGEM;
    private const string LAST_MONTH = '2026-11';
    private const int MAX_RETRIES = 3;

    private MockClock $clock;
    private HoyoverseGameProfile $profile;
    private GenshinImpactService $game;
    private DiaryMonthSync $sync;
    private SyncDiaryPageProfileHandler $handler;

    /** @var array<string, HoyoverseDiaryMonth> */
    private array $months = [];

    /** @var list<HoyoverseDiaryEntry> */
    private array $entries = [];

    /** @var list<SyncDiaryPageProfileMessage> */
    private array $queue = [];

    /** Amounts that HoYoLAB answers, in the order of its pages, with the current ledger of the month */
    private array $ledger = [];

    /** @var int|false|null null: the sum of the ledger, false: the request of the total fails */
    private int|false|null $officialTotal = null;

    /** @var array<int, int> page => how many times it fails yet */
    private array $failures = [];

    /** @var list<int> */
    private array $requestedPages = [];

    private int $failedDispatches = 0;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-02 00:00:00', 'Europe/Rome');
        $this->profile = (new HoyoverseGameProfile())
            ->setAccount(new HoyoverseAccount())
            ->setGameId(GenshinImpactService::GAME_ID)
            ->setRegion('os_euro');
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'id'))->setValue($this->profile, 1);

        $this->game = $this->createStub(GenshinImpactService::class);
        $this->game->method('getDiaryPeriod')->willReturnCallback(static fn (\DateTimeInterface $date): string => $date->format('m'));
        $this->game->method('getDiaryCurrencies')->willReturn([GameDiaryCurrency::PRIMOGEM, GameDiaryCurrency::MORA]);
        $this->game->method('getDiaryEntries')->willReturnCallback($this->answerEntries(...));
        $this->game->method('getDiaryTotal')->willReturnCallback(
            fn (): int => $this->officialTotal !== false ? $this->officialTotal ?? array_sum($this->ledger) : throw new RetrieveDiaryDataException('Failed request, HTTP status 500')
        );

        $profileRepository = $this->createStub(HoyoverseGameProfileRepository::class);
        $profileRepository->method('find')->willReturn($this->profile);

        $this->sync = new DiaryMonthSync(
            $this->createEntityManager(),
            $monthRepository = $this->createMonthRepository(),
            $this->createEntryRepository(),
            new HoyoverseServerTimezoneResolver(),
            new LockFactory(new InMemoryStore()),
            $this->clock,
        );
        $this->handler = new SyncDiaryPageProfileHandler(
            $profileRepository,
            $this->parsingCookieUtils(),
            new ServiceLocator([GenshinImpactService::GAME_ID => fn () => $this->game]),
            new NullLogger(),
            $this->createStub(UnifiedNotificationService::class),
        );
        $this->handler->setMonthRepository($monthRepository);
        $this->handler->setMonthSync($this->sync);
        $this->handler->setBus($this->createBus());
    }

    public function testTheOldEntriesAreShownUntilEveryPageHasArrived(): void
    {
        $this->storeOldMonth([7, 8]);
        $this->ledger = array_fill(0, 230, 10);
        $this->officialTotal = 2300;

        $this->start();
        $this->workOnce();
        $this->workOnce();
        self::assertSame([7, 8], $this->shownAmounts());
        self::assertSame(3, $this->month()->getPage());
        self::assertSame(DiaryMonthStatus::Running, $this->monthStatus());

        $this->work();
        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
        self::assertTrue($this->month()->isComplete());
        self::assertSame(2300, $this->month()->getOfficialTotal());
        self::assertSame([1, 2, 3], $this->requestedPages);
        self::assertEquals($this->clock->now(), $this->month()->getUpdatedAt());
    }

    public function testAMonthOfExactlyFullPagesEndsWithAnEmptyOne(): void
    {
        $this->ledger = array_fill(0, 100, 10);

        $this->start();
        $this->work();

        self::assertCount(100, $this->shownAmounts());
        self::assertSame([1, 2], $this->requestedPages);
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
    }

    public function testAPageTriedAgainIsStoredOnce(): void
    {
        $this->ledger = range(1, 230);
        $this->failures = [2 => 2];

        $this->start();
        $this->work();

        self::assertSame([1, 2, 2, 2, 3], $this->requestedPages);
        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
    }

    public function testAPageSavedWithoutTheMessageOfTheNextOneIsNotStoredTwice(): void
    {
        $this->ledger = range(1, 230);

        $this->start();
        $this->failedDispatches = 2;
        $this->work();

        self::assertSame([1, 2, 3], $this->requestedPages);
        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
    }

    public function testAFailedMonthKeepsTheOldEntriesAndTheNextSyncContinuesFromThePageThatFailed(): void
    {
        $this->storeOldMonth([7, 8]);
        $this->ledger = range(1, 230);
        $this->failures = [3 => 1 + self::MAX_RETRIES];

        $this->start();
        $this->work();

        self::assertSame(DiaryMonthStatus::Failed, $this->monthStatus());
        self::assertSame('API returned error retcode [10307]', $this->month()->getError());
        self::assertSame([7, 8], $this->shownAmounts());
        self::assertTrue($this->month()->isComplete(), 'The entries shown are still a whole month');

        $this->requestedPages = [];
        $this->clock->modify('+1 day');
        self::assertSame(3, $this->start()?->getPage());
        self::assertNull($this->month()->getError());
        $this->work();

        self::assertSame([3], $this->requestedPages);
        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
    }

    public function testAFailureAfterThePageWasSavedContinuesFromTheNextOne(): void
    {
        $this->ledger = range(1, 230);

        $this->start();
        $this->failedDispatches = 1 + self::MAX_RETRIES;
        $this->work();
        self::assertSame(DiaryMonthStatus::Failed, $this->monthStatus());
        self::assertSame('queue down', $this->month()->getError());

        self::assertSame(2, $this->start()?->getPage());
        $this->work();
        self::assertSame([1, 2, 3], $this->requestedPages);
        self::assertSame($this->ledger, $this->shownAmounts());
    }

    public function testAFailedMessageTriedAgainByHandContinuesTheSync(): void
    {
        $this->ledger = range(1, 130);
        $this->failures = [2 => 1 + self::MAX_RETRIES];
        $this->start();
        $this->work();
        self::assertSame(DiaryMonthStatus::Failed, $this->monthStatus());

        $this->queue[] = $this->message(2);
        $this->work();

        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
    }

    public function testAnOldMessageDoesNothing(): void
    {
        $this->ledger = range(1, 130);
        $this->queue[] = $this->message(1);
        $this->work();
        self::assertSame([], $this->requestedPages, 'No sync of the month was started');

        $this->start();
        $this->work();
        $this->requestedPages = [];

        foreach ([1, 2, 3] as $page) {
            $this->queue[] = $this->message($page);
        }
        $this->work();

        self::assertSame([], $this->requestedPages);
        self::assertSame($this->ledger, $this->shownAmounts());
    }

    public function testAMonthThatDoesNotAddUpIsMarkedAndTheDailyTaskGivesUpAfterThreeDownloads(): void
    {
        $this->ledger = [100, 200];
        $this->officialTotal = 350;

        foreach ([1, 2, 3] as $download) {
            $this->startIncompleteMonths(self::LAST_MONTH);
            $this->work();
            self::assertSame($download, $this->month()->getMismatches());
        }

        self::assertSame(DiaryMonthStatus::Mismatch, $this->monthStatus());
        self::assertFalse($this->month()->isComplete());
        self::assertSame('The downloaded entries add up to 300, but the total of HoYoLAB is 350.', $this->month()->getError());
        self::assertSame([100, 200], $this->shownAmounts());
        self::assertSame([], $this->startIncompleteMonths(self::LAST_MONTH));

        // The button still works, and a right download ends it
        $this->ledger = [100, 200, 50];
        self::assertSame(1, $this->start()?->getPage());
        $this->work();
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
        self::assertSame(0, $this->month()->getMismatches());
    }

    public function testADownloadThatDoesNotAddUpDoesNotReplaceACompleteMonth(): void
    {
        $this->ledger = [100, 200];
        $this->start();
        $this->work();
        self::assertTrue($this->month()->isComplete());

        // An empty answer for a month that has entries
        $this->ledger = [];
        $this->officialTotal = 300;
        $this->start();
        $this->work();

        self::assertSame(DiaryMonthStatus::Mismatch, $this->monthStatus());
        self::assertSame('The downloaded entries add up to 0, but the total of HoYoLAB is 300.', $this->month()->getError());
        self::assertTrue($this->month()->isComplete(), 'The entries shown are still a whole month');
        self::assertSame([100, 200], $this->shownAmounts());
        self::assertSame([], $this->startIncompleteMonths(self::LAST_MONTH));

        $this->ledger = [100, 150];
        $this->start();
        $this->work();
        self::assertSame([100, 200], $this->shownAmounts());

        $this->ledger = [100, 150, 50];
        $this->start();
        $this->work();
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
        self::assertSame([100, 150, 50], $this->shownAmounts(), 'Without the entries of the downloads left out');
    }

    public function testAMonthWithoutItsTotalFailsAndTheDailyTaskTakesItAgain(): void
    {
        $this->ledger = range(1, 130);
        $this->officialTotal = false;

        $this->start();
        $this->work();
        self::assertSame(DiaryMonthStatus::Failed, $this->monthStatus());
        self::assertSame('Failed request, HTTP status 500', $this->month()->getError());
        self::assertFalse($this->month()->isComplete());
        self::assertSame([], $this->shownAmounts());

        $this->requestedPages = [];
        $this->officialTotal = array_sum($this->ledger);
        self::assertSame(2, $this->startIncompleteMonths(self::LAST_MONTH)[0]->getPage());
        $this->work();
        self::assertSame([2], $this->requestedPages);
        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertSame(DiaryMonthStatus::Complete, $this->monthStatus());
    }

    public function testTheCurrentMonthIsNeverCompleteAndStartsAgainWhenItIsOver(): void
    {
        $this->clock->modify('2026-11-20 12:00:00');
        $this->ledger = [100];
        $this->officialTotal = 100;

        $this->start();
        $this->work();
        self::assertSame(DiaryMonthStatus::InProgress, $this->monthStatus());
        self::assertFalse($this->month()->isComplete());

        // Left halfway while the month was running: its pages have moved since
        $this->ledger = range(1, 130);
        $this->failures = [2 => 1 + self::MAX_RETRIES];
        $this->start();
        $this->work();
        self::assertSame(DiaryMonthStatus::Failed, $this->monthStatus());
        self::assertSame([100], $this->shownAmounts());

        $this->clock->modify('2026-12-02 00:00:00');
        $this->ledger = range(1, 250);
        $this->officialTotal = array_sum($this->ledger);
        self::assertCount(1, $this->startIncompleteMonths(self::LAST_MONTH));
        $this->work();
        self::assertSame($this->ledger, $this->shownAmounts());
        self::assertTrue($this->month()->isComplete());
    }

    public function testAMonthIsSyncedOnceAtATimeUntilItsSyncStalls(): void
    {
        self::assertNotNull($this->start());
        self::assertNull($this->start());

        $this->clock->modify('+59 minutes');
        self::assertNull($this->start());

        $this->clock->modify('+1 minute');
        self::assertSame(DiaryMonthStatus::Failed, $this->monthStatus());
        self::assertNotNull($this->start());
        self::assertSame(DiaryMonthStatus::Running, $this->monthStatus());
    }

    public function testAvailableMonths(): void
    {
        $this->clock->modify('2026-12-31 12:00:00');
        self::assertSame(['2026-12', '2026-11', '2026-10'], $this->sync->getAvailablePeriods($this->profile));

        // Already January in Asia, still December in Europe
        $this->clock->modify('2026-12-31 18:00:00');
        self::assertSame('2026-12', $this->sync->getAvailablePeriods($this->profile)[0]);
        $this->profile->setRegion('os_asia');
        self::assertSame('2027-01', $this->sync->getAvailablePeriods($this->profile)[0]);
        self::assertFalse($this->sync->isOver($this->profile, '2026-12'), 'The last entries may still come');
        self::assertTrue($this->sync->isOver($this->profile, '2026-11'));

        $this->clock->modify('+13 hours');
        self::assertTrue($this->sync->isOver($this->profile, '2026-12'));
    }

    public function testTheDailyTaskStartsTheMonthsThatAreOverAndNotCompleteOneAfterTheOther(): void
    {
        $this->storeOldMonth([7]);

        $sent = [];
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (Envelope $envelope) use (&$sent): Envelope {
            $message = $envelope->getMessage();
            \assert($message instanceof SyncDiaryPageProfileMessage);
            $sent[] = [$message->getPeriod(), $message->getMonth(), $message->getCurrency(), $envelope->last(DelayStamp::class)?->getDelay() ?? 0];

            return $envelope;
        });
        $profileRepository = $this->createMock(HoyoverseGameProfileRepository::class);
        $profileRepository->method('find')->willReturn($this->profile);
        $profileRepository->expects($this->exactly(2))->method('findEligibleProfileIds')->with('syncDiary')
            ->willReturn([['id' => 1, 'gameId' => GenshinImpactService::GAME_ID]]);
        $handler = new SyncDiaryBatchHandler($profileRepository, $bus, new NullLogger());
        $handler->setLocatorByGameId(new ServiceLocator([GenshinImpactService::GAME_ID => fn () => $this->game]));
        $handler->setMonthSync($this->sync);

        $handler(new SyncDiaryBatchMessage());
        self::assertSame([
            ['2026-10', '10', GameDiaryCurrency::PRIMOGEM, 0],
            ['2026-10', '10', GameDiaryCurrency::MORA, 45000],
            ['2026-11', '11', GameDiaryCurrency::MORA, 90000],
        ], $sent, 'Not the Primogems of November, complete, nor December, not over');

        $handler(new SyncDiaryBatchMessage());
        self::assertCount(3, $sent, 'They are running');
    }

    private function start(): ?SyncDiaryPageProfileMessage
    {
        $message = $this->sync->start($this->profile, $this->game, self::CURRENCY, self::LAST_MONTH);
        if ($message !== null) {
            $this->queue[] = $message;
        }

        return $message;
    }

    /**
     * The messages of the tested month and currency, which are queued too.
     *
     * @return list<SyncDiaryPageProfileMessage>
     */
    private function startIncompleteMonths(string $period): array
    {
        $messages = array_values(array_filter(
            $this->sync->startIncompleteMonths($this->profile, $this->game),
            static fn (SyncDiaryPageProfileMessage $message): bool => $message->getPeriod() === $period && $message->getCurrency() === self::CURRENCY,
        ));
        array_push($this->queue, ...$messages);

        return $messages;
    }

    private function message(int $page): SyncDiaryPageProfileMessage
    {
        return new SyncDiaryPageProfileMessage(1, self::CURRENCY, '11', self::LAST_MONTH, $page);
    }

    private function work(): void
    {
        while ($this->queue !== []) {
            $this->workOnce();
        }
    }

    private function workOnce(): void
    {
        $message = array_shift($this->queue);
        for ($attempt = 0; ; ++$attempt) {
            try {
                ($this->handler)($message);

                return;
            } catch (\RuntimeException $exception) {
                $envelope = new Envelope($message);
                $event = new WorkerMessageFailedEvent($envelope, 'hoyoverse_diary', new HandlerFailedException($envelope, [$exception]));
                if ($attempt < self::MAX_RETRIES) {
                    $event->setForRetry();
                }
                $this->sync->onMessageFailed($event);
                if ($attempt === self::MAX_RETRIES) {
                    return;
                }
                self::assertSame(DiaryMonthStatus::Running, $this->monthStatus(), 'Messenger tries again');
            }
        }
    }

    private function month(): HoyoverseDiaryMonth
    {
        return $this->months[self::LAST_MONTH . self::CURRENCY->value];
    }

    private function monthStatus(): DiaryMonthStatus
    {
        return $this->month()->getStatusAt($this->clock->now());
    }

    /**
     * @return list<int>
     */
    private function shownAmounts(): array
    {
        return array_values(array_map(
            static fn (HoyoverseDiaryEntry $entry): int => (int) $entry->getAmount(),
            array_filter($this->entries, static fn (HoyoverseDiaryEntry $entry): bool => !$entry->isStaged() && $entry->getPeriod() === self::LAST_MONTH),
        ));
    }

    /**
     * @param list<int> $amounts
     */
    private function storeOldMonth(array $amounts): void
    {
        $month = new HoyoverseDiaryMonth($this->profile, self::CURRENCY, self::LAST_MONTH);
        $month->finish(DiaryMonthStatus::Complete, null, null, $this->clock->now());
        $this->months[self::LAST_MONTH . self::CURRENCY->value] = $month;
        foreach ($amounts as $amount) {
            $this->entries[] = self::entry($amount);
        }
    }

    private static function entry(int $amount): HoyoverseDiaryEntry
    {
        return (new HoyoverseDiaryEntry())->setPeriod(self::LAST_MONTH)->setCurrency(self::CURRENCY)->setAmount($amount);
    }

    /**
     * @return list<HoyoverseDiaryEntry>
     */
    private function answerEntries(RuntimeAccountData $account, GameDiaryCurrency $currency, string $month, string $period, int $page, int $pageSize): array
    {
        self::assertSame([self::CURRENCY, '11', self::LAST_MONTH], [$currency, $month, $period]);
        $this->requestedPages[] = $page;
        if (($this->failures[$page] ?? 0) > 0) {
            --$this->failures[$page];
            // Also a game maintenance fails the page
            throw new RetrieveDiaryDataException('API returned error retcode [10307]: ')->setHoyolabRetcode(10307);
        }

        return array_map(self::entry(...), \array_slice($this->ledger, ($page - 1) * $pageSize, $pageSize));
    }

    private function createBus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (SyncDiaryPageProfileMessage $message): Envelope {
            if ($this->failedDispatches > 0) {
                --$this->failedDispatches;
                throw new \RuntimeException('queue down');
            }
            $this->queue[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    private function createEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof HoyoverseDiaryEntry) {
                $this->entries[] = $entity;
            } elseif ($entity instanceof HoyoverseDiaryMonth) {
                $this->months[$entity->getPeriod() . $entity->getCurrency()->value] = $entity;
            }
        });

        return $entityManager;
    }

    private function createMonthRepository(): HoyoverseDiaryMonthRepository
    {
        $repository = $this->createStub(HoyoverseDiaryMonthRepository::class);
        $repository->method('findMonth')->willReturnCallback(
            fn (HoyoverseGameProfile $profile, GameDiaryCurrency $currency, string $period): ?HoyoverseDiaryMonth => $this->months[$period . $currency->value] ?? null
        );
        $repository->method('markFailed')->willReturnCallback(function (int $profileId, GameDiaryCurrency $currency, string $period, int $page, string $error): void {
            $month = $this->months[$period . $currency->value];
            self::assertContains($month->getPage() - $page, [0, 1]);
            (new \ReflectionProperty($month, 'status'))->setValue($month, DiaryMonthStatus::Failed);
            (new \ReflectionProperty($month, 'error'))->setValue($month, $error);
        });

        return $repository;
    }

    private function createEntryRepository(): HoyoverseDiaryEntryRepository
    {
        $ofMonth = static fn (HoyoverseDiaryEntry $entry, GameDiaryCurrency $currency, string $period): bool => $entry->getCurrency() === $currency && $entry->getPeriod() === $period;

        $repository = $this->createStub(HoyoverseDiaryEntryRepository::class);
        $repository->method('sumStaged')->willReturnCallback(fn (HoyoverseGameProfile $profile, GameDiaryCurrency $currency, string $period): int => array_sum(array_map(
            static fn (HoyoverseDiaryEntry $entry): int => $entry->isStaged() && $ofMonth($entry, $currency, $period) ? (int) $entry->getAmount() : 0,
            $this->entries,
        )));
        $repository->method('deleteStaged')->willReturnCallback(function (HoyoverseGameProfile $profile, GameDiaryCurrency $currency, string $period) use ($ofMonth): void {
            $this->entries = array_values(array_filter($this->entries, static fn (HoyoverseDiaryEntry $entry): bool => !$entry->isStaged() || !$ofMonth($entry, $currency, $period)));
        });
        $repository->method('publishStaged')->willReturnCallback(function (HoyoverseGameProfile $profile, GameDiaryCurrency $currency, string $period) use ($ofMonth): void {
            $this->entries = array_values(array_filter($this->entries, static fn (HoyoverseDiaryEntry $entry): bool => $entry->isStaged() || !$ofMonth($entry, $currency, $period)));
            foreach ($this->entries as $entry) {
                if ($ofMonth($entry, $currency, $period)) {
                    $entry->setStaged(false);
                }
            }
        });

        return $repository;
    }
}
