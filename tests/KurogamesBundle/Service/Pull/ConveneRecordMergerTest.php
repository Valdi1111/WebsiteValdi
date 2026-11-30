<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\GamesBundle\Model\Pull\Manual\FillerPlan;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Model\Pull\ConveneRecord;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Pull\ConveneRecordMerger;
use App\KurogamesBundle\Service\Pull\ConveneUrlImportService;
use App\KurogamesBundle\Service\Pull\ManualPullService;
use App\Tests\KurogamesBundle\Service\Catalog\WwCatalogFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Merge of the convene records of one banner type: identity (type, time, position in the second), insert-only,
 * conflicts checked before any write, and the short oldest second of the 6-month window.
 */
#[AllowMockObjectsWithoutExpectations]
class ConveneRecordMergerTest extends TestCase
{
    private const int TYPE = 1;

    /** @var list<KurogamesPull> */
    private array $persisted = [];
    private int $flushes = 0;
    /** @var list<int> */
    private array $realigned = [];

    /**
     * @param array<string, array{id: int, resourceId: ?int}> $stored
     */
    private function createMerger(array $stored, ?WwCatalog $catalog = null): ConveneRecordMerger
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $entityManager->method('flush')->willReturnCallback(function (): void {
            ++$this->flushes;
        });

        $repository = $this->createMock(KurogamesPullRepository::class);
        $repository->method('findIdentityMap')->willReturn($stored);

        $manualPullService = $this->createMock(ManualPullService::class);
        $manualPullService->method('realign')->willReturnCallback(function (KurogamesGameProfile $profile, int $type): FillerPlan {
            $this->realigned[] = $type;

            return new FillerPlan(warnings: ['realign warning']);
        });

        return new ConveneRecordMerger($entityManager, $repository, $manualPullService, $catalog ?? new WwCatalog(new ArrayAdapter()));
    }

    private static function profile(): KurogamesGameProfile
    {
        return (new KurogamesGameProfile())->setGameUid('600000001')->setRegion('Europe');
    }

    private static function record(string $pulledAt, int $position, int $resourceId = 21040023, int $type = self::TYPE): ConveneRecord
    {
        return new ConveneRecord($type, $pulledAt, $position, $resourceId, KurogamesPull::RESOURCE_TYPE_WEAPON, 'Originite: Type IV', 3, KurogamesPull::SOURCE_GAME);
    }

    /**
     * @return list<string>
     */
    private function persistedIdentities(): array
    {
        return array_map(
            static fn (KurogamesPull $pull): string => $pull->getPulledAt()->format('Y-m-d H:i:s').'|'.$pull->getGroupPosition().'|'.$pull->getResourceId(),
            $this->persisted,
        );
    }

    public function testNormalizeNumbersTheRecordsOfASecondFromTheMostRecentOne(): void
    {
        $records = ConveneUrlImportService::normalize(3, [
            ['cardPoolType' => 'Weapons Accurate Modulation', 'resourceId' => 1503, 'qualityLevel' => 5, 'resourceType' => 'Resonator', 'name' => 'Verina', 'count' => 1, 'time' => '2026-07-12 22:46:44'],
            ['cardPoolType' => 'Weapons Accurate Modulation', 'resourceId' => 21040023, 'qualityLevel' => 3, 'resourceType' => 'Weapon', 'name' => 'Originite: Type IV', 'count' => 1, 'time' => '2026-07-12 22:46:44'],
            ['cardPoolType' => 'Weapons Accurate Modulation', 'resourceId' => '21020044', 'qualityLevel' => '4', 'resourceType' => 'Arma', 'name' => 'Variation', 'count' => 1, 'time' => '2026-07-12 22:46:22'],
        ]);

        $this->assertSame(
            [[3, '2026-07-12 22:46:44', 0, 1503, 'resonator', 5], [3, '2026-07-12 22:46:44', 1, 21040023, 'weapon', 3], [3, '2026-07-12 22:46:22', 0, 21020044, 'unknown', 4]],
            array_map(static fn (ConveneRecord $r): array => [$r->cardPoolType, $r->pulledAt, $r->groupPosition, $r->resourceId, $r->resourceType, $r->rarity], $records),
            'The requested type is used, never the localized text of the record',
        );
        $this->assertSame(KurogamesPull::SOURCE_GAME, $records[0]->source);
    }

    public function testNormalizeRefusesARecordOfUnexpectedShape(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        ConveneUrlImportService::normalize(1, [['resourceId' => 1503, 'qualityLevel' => 5, 'time' => '12/07/2026']]);
    }

    public function testInsertsNewIdentitiesAndRealignsTheBanner(): void
    {
        $result = $this->createMerger([])->merge(self::profile(), self::TYPE, [
            self::record('2026-10-01 19:18:44', 0, 1503),
            self::record('2026-07-12 22:46:44', 0),
            self::record('2026-07-12 22:46:44', 1, 21020044),
        ]);

        $this->assertSame(3, $result->imported);
        $this->assertSame(0, $result->skipped);
        $this->assertSame(['2026-10-01 19:18:44|0|1503', '2026-07-12 22:46:44|0|21040023', '2026-07-12 22:46:44|1|21020044'], $this->persistedIdentities());
        $this->assertSame(1, $this->flushes);
        $this->assertSame([self::TYPE], $this->realigned);
        $this->assertSame(['realign warning'], $result->warnings);

        $pull = $this->persisted[0];
        $this->assertSame(self::TYPE, $pull->getCardPoolType());
        $this->assertSame(KurogamesPull::SOURCE_GAME, $pull->getSource());
        $this->assertNull($pull->isUp(), 'The rate-up flag is computed at read time, never stored by an import');
    }

    public function testNamesRarityAndTypeComeFromTheCatalogWhenItKnowsTheItem(): void
    {
        $merger = $this->createMerger([], WwCatalogFixture::builtCatalog(new ArrayAdapter()));
        $merger->merge(self::profile(), self::TYPE, [
            new ConveneRecord(self::TYPE, '2026-07-12 22:46:44', 0, 1503, KurogamesPull::RESOURCE_TYPE_UNKNOWN, 'Verina (localized)', 4, KurogamesPull::SOURCE_WUWATRACKER),
            new ConveneRecord(self::TYPE, '2026-07-12 22:46:40', 0, 99999999, KurogamesPull::RESOURCE_TYPE_WEAPON, 'Not in the catalog', 3, KurogamesPull::SOURCE_WUWATRACKER),
        ]);

        $this->assertSame(['Verina', 5, KurogamesPull::RESOURCE_TYPE_RESONATOR], [$this->persisted[0]->getName(), $this->persisted[0]->getRarity(), $this->persisted[0]->getResourceType()]);
        $this->assertSame(['Not in the catalog', 3, KurogamesPull::RESOURCE_TYPE_WEAPON], [$this->persisted[1]->getName(), $this->persisted[1]->getRarity(), $this->persisted[1]->getResourceType()]);
        $this->assertSame(KurogamesPull::SOURCE_WUWATRACKER, $this->persisted[0]->getSource());
    }

    public function testSkipsStoredIdentitiesAndIgnoresManualAndFillerRows(): void
    {
        $stored = [
            '2026-07-12 22:46:44|0' => ['id' => 1, 'resourceId' => 21040023],
            '2026-07-12 22:46:44|1' => ['id' => 2, 'resourceId' => 21020044],
            // Filler of the missing pulls feature at the same second: never an identity of a record
            '2026-07-12 22:46:44|-1' => ['id' => 3, 'resourceId' => null],
        ];

        $result = $this->createMerger($stored)->merge(self::profile(), self::TYPE, [
            self::record('2026-10-01 19:18:44', 0, 1503),
            self::record('2026-07-12 22:46:44', 0),
            self::record('2026-07-12 22:46:44', 1, 21020044),
        ]);

        $this->assertSame(1, $result->imported);
        $this->assertSame(2, $result->skipped);
        $this->assertSame(['2026-10-01 19:18:44|0|1503'], $this->persistedIdentities());
    }

    public function testAConflictAbortsTheBannerBeforeAnyWrite(): void
    {
        $merger = $this->createMerger(['2026-09-01 10:00:00|0' => ['id' => 1, 'resourceId' => 1503]]);

        try {
            $merger->merge(self::profile(), self::TYPE, [
                self::record('2026-10-01 19:18:44', 0, 1304),
                self::record('2026-09-01 10:00:00', 0, 21040023),
                self::record('2026-07-12 22:46:44', 0),
            ]);
            $this->fail('A stored identity with another item must abort the banner.');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('2026-09-01 10:00:00 (#0)', $e->getMessage());
            $this->assertStringContainsString('import aborted for this banner', $e->getMessage());
        }

        $this->assertSame([], $this->persisted);
        $this->assertSame(0, $this->flushes);
        $this->assertSame([], $this->realigned);
    }

    public function testAShorterOldestSecondAtTheEdgeOfTheWindowIsLeftOutWithoutConflict(): void
    {
        // A stored 10-pull of which the window only returns three records: their positions cannot be trusted
        $stored = [];
        for ($position = 0; $position < 10; ++$position) {
            $stored['2026-05-28 20:00:00|'.$position] = ['id' => $position + 1, 'resourceId' => 21040023 + $position];
        }

        $result = $this->createMerger($stored)->merge(self::profile(), self::TYPE, [
            self::record('2026-10-01 19:18:44', 0, 1503),
            // The same items as the stored positions 7, 8 and 9: a conflict on every position without the rule
            self::record('2026-05-28 20:00:00', 0, 21040030),
            self::record('2026-05-28 20:00:00', 1, 21040031),
            self::record('2026-05-28 20:00:00', 2, 21040032),
        ]);

        $this->assertSame(1, $result->imported);
        $this->assertSame(3, $result->skipped);
        $this->assertSame(['2026-10-01 19:18:44|0|1503'], $this->persistedIdentities());
    }

    public function testTheEdgeRuleOnlyCoversTheOldestSecond(): void
    {
        $stored = [
            '2026-09-01 10:00:00|0' => ['id' => 1, 'resourceId' => 1503],
            '2026-09-01 10:00:00|1' => ['id' => 2, 'resourceId' => 1304],
        ];

        $this->expectException(\UnexpectedValueException::class);

        // A shorter second in the middle of the history with another item is a real conflict
        $this->createMerger($stored)->merge(self::profile(), self::TYPE, [
            self::record('2026-09-01 10:00:00', 0, 1304),
            self::record('2026-07-12 22:46:44', 0),
        ]);
    }

    public function testACompleteOldestSecondIsComparedAsUsual(): void
    {
        $stored = ['2026-05-28 20:00:00|0' => ['id' => 1, 'resourceId' => 21040023]];

        // Longer than the stored second: its new position is inserted
        $result = $this->createMerger($stored)->merge(self::profile(), self::TYPE, [
            self::record('2026-05-28 20:00:00', 0),
            self::record('2026-05-28 20:00:00', 1, 21020044),
        ]);

        $this->assertSame(1, $result->imported);
        $this->assertSame(1, $result->skipped);
    }

    public function testWarnsWhenTheImportedHistoryStartsAfterTheLastStoredRecord(): void
    {
        $result = $this->createMerger(['2026-01-10 08:00:00|0' => ['id' => 1, 'resourceId' => 1503]])
            ->merge(self::profile(), self::TYPE, [self::record('2026-07-12 22:46:44', 0)]);

        $this->assertSame(1, $result->imported);
        $this->assertCount(2, $result->warnings);
        $this->assertStringContainsString('Possible gap in the Featured Resonator Convene history between 2026-01-10 08:00:00 and 2026-07-12 22:46:44', $result->warnings[0]);
    }

    public function testRefusesRecordsRepeatingAnIdentityOrOfAnotherType(): void
    {
        $merger = $this->createMerger([]);

        try {
            $merger->merge(self::profile(), self::TYPE, [self::record('2026-07-12 22:46:44', 0), self::record('2026-07-12 22:46:44', 0, 1503)]);
            $this->fail('A repeated identity must be refused.');
        } catch (\UnexpectedValueException $e) {
            $this->assertStringContainsString('twice', $e->getMessage());
        }

        $this->expectException(\UnexpectedValueException::class);
        $merger->merge(self::profile(), self::TYPE, [self::record('2026-07-12 22:46:44', 0, 1503, 3)]);
    }

    public function testAnEmptyBannerOnlyRealigns(): void
    {
        $result = $this->createMerger([])->merge(self::profile(), 13, []);

        $this->assertSame([0, 0], [$result->imported, $result->skipped]);
        $this->assertSame([13], $this->realigned);
        $this->assertSame(0, $this->flushes);
    }
}
