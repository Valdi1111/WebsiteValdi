<?php

namespace App\Tests\HoyoverseBundle\Controller;

use App\HoyoverseBundle\Controller\ApiGameProfilesController;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseDiaryMonth;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Profile\SyncDiaryPageProfileMessage;
use App\HoyoverseBundle\Model\Diary\DiaryMonthStatus;
use App\HoyoverseBundle\Model\Diary\GameDiaryCurrency;
use App\HoyoverseBundle\Model\Diary\SyncDiaryRequest;
use App\HoyoverseBundle\Repository\HoyoverseDiaryEntryRepository;
use App\HoyoverseBundle\Repository\HoyoverseDiaryMonthRepository;
use App\HoyoverseBundle\Service\Diary\DiaryMonthSync;
use App\HoyoverseBundle\Service\HonkaiImpact3rdService;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use App\HoyoverseBundle\Service\ZenlessZoneZeroService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

class ApiGameProfilesDiaryControllerTest extends TestCase
{
    private MockClock $clock;
    private HoyoverseAccount $account;
    private HoyoverseGameProfile $profile;

    /** @var list<HoyoverseDiaryMonth> newest first */
    private array $months = [];

    /** @var list<Envelope> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-26 22:00:00', 'Europe/Rome');
        $this->account = new HoyoverseAccount();
        $this->profile = (new HoyoverseGameProfile())
            ->setAccount($this->account)
            ->setGameId(ZenlessZoneZeroService::GAME_ID)
            ->setRegion('prod_gf_eu')
            ->setNickname('Proxy');
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'id'))->setValue($this->profile, 4);
    }

    private function createController(): ApiGameProfilesController
    {
        $controller = new ApiGameProfilesController(
            $this->createStub(EntityManagerInterface::class),
            new ServiceLocator([
                ZenlessZoneZeroService::GAME_ID => static fn () => new ZenlessZoneZeroService(new NullLogger()),
                HonkaiImpact3rdService::GAME_ID => static fn () => new HonkaiImpact3rdService(new NullLogger()),
            ]),
            '',
        );
        $controller->setContainer(new Container());

        return $controller;
    }

    private function createMonthRepository(): HoyoverseDiaryMonthRepository
    {
        $repository = $this->createStub(HoyoverseDiaryMonthRepository::class);
        $repository->method('findByProfile')->willReturnCallback(fn (): array => $this->months);
        $repository->method('findMonth')->willReturnCallback(fn (HoyoverseGameProfile $profile, GameDiaryCurrency $currency, string $period): ?HoyoverseDiaryMonth => array_find(
            $this->months,
            static fn (HoyoverseDiaryMonth $month): bool => $month->getCurrency() === $currency && $month->getPeriod() === $period,
        ));

        return $repository;
    }

    private function createSync(): DiaryMonthSync
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $entityManager->method('persist')->willReturnCallback(function (HoyoverseDiaryMonth $month): void {
            if (!\in_array($month, $this->months, true)) {
                $this->months[] = $month;
            }
        });

        return new DiaryMonthSync(
            $entityManager,
            $this->createMonthRepository(),
            $this->createStub(HoyoverseDiaryEntryRepository::class),
            new HoyoverseServerTimezoneResolver(),
            new LockFactory(new InMemoryStore()),
            $this->clock,
        );
    }

    private function sync(string $period): int
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(fn (Envelope $envelope): Envelope => $this->dispatched[] = $envelope);

        return $this->createController()
            ->apiGameProfileDiarySync(new SyncDiaryRequest($period), $this->account, $this->profile, $this->createSync(), $bus)
            ->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        $entryRepository = $this->createStub(HoyoverseDiaryEntryRepository::class);
        $entryRepository->method('findDistinctPeriods')->willReturn(['2026-11']);

        return json_decode((string) $this->createController()->apiGameProfileDiaryMeta(
            $this->account,
            $this->profile,
            $entryRepository,
            $this->createMonthRepository(),
            $this->createSync(),
            $this->clock,
        )->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testMetaGivesTheStateOfTheMonthsAndTheOnesThatCanBeSynced(): void
    {
        $complete = new HoyoverseDiaryMonth($this->profile, GameDiaryCurrency::POLYCHROME, '2026-11');
        $complete->finish(DiaryMonthStatus::Complete, 10080, null, new \DateTimeImmutable('2026-12-02 00:01:00 +01:00'));
        $stalled = new HoyoverseDiaryMonth($this->profile, GameDiaryCurrency::MASTER_TAPE, '2026-11');
        $stalled->start(new \DateTimeImmutable('2026-12-02 00:00:00 +01:00'));
        $this->months = [$complete, $stalled];

        $meta = $this->meta();
        self::assertSame(['2026-11'], $meta['periods']);
        self::assertSame([
            ['period' => '2026-12', 'over' => false],
            ['period' => '2026-11', 'over' => true],
            ['period' => '2026-10', 'over' => true],
        ], $meta['available_periods']);
        self::assertSame([
            [
                'period' => '2026-11', 'currency' => 'polychrome', 'status' => 'complete', 'complete' => true, 'page' => 1,
                'updated_at' => '2026-12-02T00:01:00+01:00', 'error' => null, 'official_total' => 10080,
            ],
            [
                'period' => '2026-11', 'currency' => 'master_tape', 'status' => 'failed', 'complete' => false, 'page' => 1,
                'updated_at' => '2026-12-02T00:00:00+01:00', 'error' => null, 'official_total' => null,
            ],
        ], $meta['months']);
    }

    public function testMetaOfAGameWithoutDiary(): void
    {
        $this->profile->setGameId(HonkaiImpact3rdService::GAME_ID);

        $meta = $this->meta();
        self::assertSame([[], []], [$meta['currencies'], $meta['available_periods']]);
    }

    public function testSyncOfAMonthOnceAtATime(): void
    {
        self::assertSame(202, $this->sync('2026-12'));

        $sent = array_map(static function (Envelope $envelope): array {
            $message = $envelope->getMessage();
            \assert($message instanceof SyncDiaryPageProfileMessage);

            return [$message->getGameProfileId(), $message->getCurrency(), $message->getMonth(), $message->getPeriod(), $message->getPage(), $envelope->last(DelayStamp::class)?->getDelay()];
        }, $this->dispatched);
        self::assertSame([
            [4, GameDiaryCurrency::POLYCHROME, '202612', '2026-12', 1, null],
            [4, GameDiaryCurrency::MASTER_TAPE, '202612', '2026-12', 1, 45000],
        ], $sent);
        self::assertSame(['running', 'running'], array_column($this->meta()['months'], 'status'));

        try {
            $this->sync('2026-12');
            self::fail('The month is running');
        } catch (ConflictHttpException $e) {
            self::assertSame('This month is already being synced.', $e->getMessage());
        }
        self::assertCount(2, $this->dispatched);

        // One currency is over: only that one starts again
        $this->months[0]->finish(DiaryMonthStatus::InProgress, null, null, $this->clock->now());
        self::assertSame(202, $this->sync('2026-12'));
        self::assertCount(3, $this->dispatched);
    }

    public function testSyncRefusesTheMonthsThatHoyolabDoesNotHave(): void
    {
        foreach (['2026-09', '2027-01', '12', ''] as $period) {
            try {
                $this->sync($period);
                self::fail('Refused: ' . $period);
            } catch (BadRequestHttpException $e) {
                self::assertSame('HoYoLAB does not have this month.', $e->getMessage());
            }
        }
        self::assertSame([], $this->dispatched);
    }

    public function testSyncRefusesAGameWithoutDiary(): void
    {
        $this->profile->setGameId(HonkaiImpact3rdService::GAME_ID);

        $this->expectException(BadRequestHttpException::class);
        $this->sync('2026-12');
    }

    public function testSyncRefusesTheProfileOfAnotherAccount(): void
    {
        $this->profile->setAccount(new HoyoverseAccount());

        $this->expectException(BadRequestHttpException::class);
        $this->sync('2026-12');
    }
}
