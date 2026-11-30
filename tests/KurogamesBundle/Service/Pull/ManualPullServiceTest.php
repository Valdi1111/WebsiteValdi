<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\GamesBundle\Exception\ManualPullViolationException;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\Manual\CreateManualPullRequest;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\Pull\ManualPullGuard;
use App\GamesBundle\Service\Pull\PullGapPlanner;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Pull\ConveneRecordMerger;
use App\KurogamesBundle\Service\Pull\KurogamesPullStatsCalculator;
use App\KurogamesBundle\Service\Pull\ManualPullService;
use App\KurogamesBundle\Service\WutheringWavesService;
use App\Tests\KurogamesBundle\Service\Catalog\WwCatalogFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Missing pulls of the convene banners over an in-memory table: manual S, declared pity, fillers at negative
 * positions (they never take the identity of a record).
 */
#[AllowMockObjectsWithoutExpectations]
class ManualPullServiceTest extends TestCase
{
    /** @var array<int, KurogamesPull> */
    private array $rows = [];
    /** @var list<KurogamesPull> */
    private array $pendingInserts = [];
    /** @var array<int, KurogamesPull> */
    private array $pendingDeletes = [];
    private int $nextId = 1;
    private LockFactory $lockFactory;
    private KurogamesGameProfile $profile;

    protected function setUp(): void
    {
        $this->lockFactory = new LockFactory(new InMemoryStore());
        $this->profile = (new KurogamesGameProfile())->setGameUid('600000001')->setRegion('Europe');
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($this->profile, 7);
    }

    private function createService(): ManualPullService
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('contains')->willReturn(true);
        $entityManager->method('persist')->willReturnCallback(function (KurogamesPull $pull): void {
            $this->pendingInserts[] = $pull;
        });
        $entityManager->method('remove')->willReturnCallback(function (KurogamesPull $pull): void {
            $this->pendingDeletes[(int) $pull->getId()] = $pull;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            foreach ($this->pendingDeletes as $id => $pull) {
                unset($this->rows[$id]);
            }
            foreach ($this->pendingInserts as $pull) {
                $this->store($pull);
            }
            $this->pendingInserts = $this->pendingDeletes = [];

            // The unique identity of the table
            $identities = array_map(static fn (KurogamesPull $pull): string => $pull->getCardPoolType().'|'.$pull->getPulledAt()->format('Y-m-d H:i:s').'|'.$pull->getGroupPosition(), $this->rows);
            $this->assertSame(\count($identities), \count(array_unique($identities)), 'Two rows share an identity');
        });

        $repository = $this->createMock(KurogamesPullRepository::class);
        $repository->method('findBannerRows')->willReturnCallback(function (KurogamesGameProfile $profile, int $type): array {
            $rows = array_values(array_filter($this->rows, static fn (KurogamesPull $pull): bool => $pull->getCardPoolType() === $type));
            usort($rows, static fn (KurogamesPull $a, KurogamesPull $b): int => [$a->getPulledAt(), $b->getGroupPosition()] <=> [$b->getPulledAt(), $a->getGroupPosition()]);

            return array_map(static fn (KurogamesPull $pull): array => [
                'id' => $pull->getId(), 'cardPoolType' => $pull->getCardPoolType(), 'pulledAt' => $pull->getPulledAt(), 'groupPosition' => $pull->getGroupPosition(),
                'resourceId' => $pull->getResourceId(), 'resourceType' => $pull->getResourceType(), 'name' => $pull->getName(), 'rarity' => $pull->getRarity(),
                'origin' => $pull->getOrigin(), 'declaredPity' => $pull->getDeclaredPity(), 'isUp' => $pull->isUp(), 'source' => $pull->getSource(),
            ], $rows);
        });
        $repository->method('findBy')->willReturnCallback(fn (array $criteria): array => array_values(array_filter(
            $this->rows,
            static fn (KurogamesPull $pull): bool => \in_array($pull->getId(), $criteria['id'], true),
        )));
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?KurogamesPull => $this->rows[$criteria['id']] ?? null);

        $planner = new PullGapPlanner();
        $catalog = WwCatalogFixture::builtCatalog(new ArrayAdapter());

        return new ManualPullService(
            $entityManager,
            $repository,
            new KurogamesPullStatsCalculator($planner, $catalog),
            $planner,
            new ManualPullGuard($planner),
            $catalog,
            new WutheringWavesService(new NullLogger()),
            $this->lockFactory,
            // 12:00 UTC is 13:00 on the Europe server
            new MockClock('2026-11-28 12:00:00 UTC'),
        );
    }

    private function store(KurogamesPull $pull): KurogamesPull
    {
        if (null === $pull->getId()) {
            (new \ReflectionProperty(KurogamesPull::class, 'id'))->setValue($pull, $this->nextId++);
        }

        return $this->rows[(int) $pull->getId()] = $pull;
    }

    private function recorded(string $pulledAt, int $rarity, int $resourceId = 21040023, int $position = 0, int $type = 1): KurogamesPull
    {
        return $this->store((new KurogamesPull())
            ->setGameProfile($this->profile)
            ->setCardPoolType($type)
            ->setPulledAt(new \DateTimeImmutable($pulledAt, new \DateTimeZone('UTC')))
            ->setGroupPosition($position)
            ->setResourceId($resourceId)
            ->setResourceType($resourceId < 10000 ? 'resonator' : 'weapon')
            ->setName('Item '.$resourceId)
            ->setRarity($rarity));
    }

    /**
     * @return list<KurogamesPull>
     */
    private function fillers(): array
    {
        return array_values(array_filter($this->rows, static fn (KurogamesPull $pull): bool => PullOrigin::Filler === $pull->getOrigin()));
    }

    public function testSuggestionsListTheFiveStarsOfTheTypeOfTheBanner(): void
    {
        $service = $this->createService();

        $resonators = $service->getSuggestions('1');
        $this->assertSame(['Jinhsi', 'Lynae', 'Verina', 'Yangyang: Xuanling'], array_values(array_intersect(array_column($resonators, 'name'), ['Jinhsi', 'Lynae', 'Verina', 'Yangyang: Xuanling', 'Aalto', 'Blooming Jadehaven'])));
        $this->assertSame(['resonator'], array_values(array_unique(array_column($resonators, 'item_type'))));
        $this->assertSame([5], array_values(array_unique(array_column($resonators, 'rarity'))));
        $jinhsi = $resonators[array_search('Jinhsi', array_column($resonators, 'name'), true)];
        $this->assertSame(['item_id' => '1304', 'name' => 'Jinhsi', 'item_type' => 'resonator', 'item_type_label' => 'Resonator', 'rarity' => 5], $jinhsi);

        $this->assertSame(['Blooming Jadehaven'], array_column($service->getSuggestions('2'), 'name'));

        $this->expectException(BadRequestHttpException::class);
        $service->getSuggestions('14');
    }

    public function testDeclaringAPityAddsFillersAtNegativePositions(): void
    {
        $this->recorded('2026-09-01 10:00:00', 3);
        $this->recorded('2026-09-01 10:00:00', 3, position: 1);
        $s = $this->recorded('2026-09-01 10:05:00', 5, 1503);
        $service = $this->createService();

        // Recorded pity 3, real pity 10: seven unknown pulls before the oldest record
        $service->declarePity($this->profile, $s, 10);

        $this->assertSame(10, $s->getDeclaredPity());
        $fillers = $this->fillers();
        $this->assertCount(7, $fillers);
        foreach ($fillers as $filler) {
            $this->assertLessThan(0, $filler->getGroupPosition(), 'A filler never takes the identity of a record');
            $this->assertSame([null, 'unknown', 0, KurogamesPull::SOURCE_MANUAL, 1], [$filler->getResourceId(), $filler->getResourceType(), $filler->getRarity(), $filler->getSource(), $filler->getCardPoolType()]);
        }

        // The recorded pity again: nothing left to correct
        $service->declarePity($this->profile, $s, 3);
        $this->assertNull($s->getDeclaredPity());
        $this->assertSame([], $this->fillers());
    }

    public function testCreatesAManualSFromTheCatalogOrFromFreeText(): void
    {
        $this->recorded('2026-09-01 10:00:00', 3);
        $anchor = $this->recorded('2026-09-01 10:05:00', 5, 1503);
        $service = $this->createService();

        $pull = $service->createManualS($this->profile, new CreateManualPullRequest('1', 'whatever', '2026-06-01 09:00:00', 70, $anchor->getId(), '1304'));

        $this->assertSame([1304, 'Jinhsi', 'resonator', 5, PullOrigin::Manual, 70, -1, KurogamesPull::SOURCE_MANUAL], [
            $pull->getResourceId(), $pull->getName(), $pull->getResourceType(), $pull->getRarity(), $pull->getOrigin(), $pull->getDeclaredPity(), $pull->getGroupPosition(), $pull->getSource(),
        ]);
        $this->assertNull($pull->isUp(), 'Computed at read time');
        $this->assertCount(69, $this->fillers());

        // Free text on the weapon banner: the type comes from the banner
        $weapon = $service->createManualS($this->profile, new CreateManualPullRequest('2', 'Some New Weapon', '2026-06-01 09:00:00', 40));
        $this->assertSame([null, 'Some New Weapon', 'weapon', 2], [$weapon->getResourceId(), $weapon->getName(), $weapon->getResourceType(), $weapon->getCardPoolType()]);

        $service->deleteManual($this->profile, $pull);
        $this->assertArrayNotHasKey((int) $pull->getId(), $this->rows);
        $this->assertSame([2], array_values(array_unique(array_map(static fn (KurogamesPull $filler): int => $filler->getCardPoolType(), $this->fillers()))), 'The fillers of the deleted S are gone');
    }

    public function testRefusesAnItemThatIsNotAFiveStarAndAFutureDate(): void
    {
        $service = $this->createService();

        try {
            // Aalto is a 4-star
            $service->createManualS($this->profile, new CreateManualPullRequest('1', 'Aalto', '2026-06-01 09:00:00', 70, null, '1403'));
            $this->fail('A 4-star must be refused.');
        } catch (ManualPullViolationException $e) {
            $this->assertSame(ManualPullViolationException::INVALID_ITEM, $e->violation);
        }

        try {
            // 13:30 on the server clock, which shows 13:00
            $service->createManualS($this->profile, new CreateManualPullRequest('1', 'Jinhsi', '2026-11-28 13:30:00', 70, null, '1304'));
            $this->fail('A date after the server time must be refused.');
        } catch (ManualPullViolationException $e) {
            $this->assertSame(ManualPullViolationException::DATE_IN_FUTURE, $e->violation);
        }

        // 12:30 server time is in the past for a Europe profile (UTC+1) although it is after 12:00 UTC
        $pull = $service->createManualS($this->profile, new CreateManualPullRequest('1', 'Jinhsi', '2026-11-28 12:30:00', 70, null, '1304'));
        $this->assertSame('2026-11-28 12:30:00', $pull->getPulledAt()->format('Y-m-d H:i:s'));
    }

    public function testOnlyManualPullsAreDeletedAndOnlySPitiesDeclared(): void
    {
        $b = $this->recorded('2026-09-01 10:00:00', 3);
        $service = $this->createService();

        try {
            $service->deleteManual($this->profile, $b);
            $this->fail('A recorded pull must not be deleted.');
        } catch (BadRequestHttpException $e) {
            $this->assertSame('Only pulls added manually can be deleted.', $e->getMessage());
        }

        $this->expectException(BadRequestHttpException::class);
        $service->declarePity($this->profile, $b, 10);
    }

    public function testAHeldProfileLockRefusesTheOperation(): void
    {
        $s = $this->recorded('2026-09-01 10:05:00', 5, 1503);
        $held = $this->lockFactory->createLock(ConveneRecordMerger::getProfileLockKey(7));
        $this->assertTrue($held->acquire());

        $this->expectException(PullProfileLockedException::class);
        $this->createService()->declarePity($this->profile, $s, 10);
    }
}
