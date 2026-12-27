<?php

namespace App\Tests\GamesBundle\Service;

use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullImportSummary;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;

/**
 * Which operations store the date of the last pulls import on the profile: those that end well, whatever they bring.
 */
class PullOperationTrackerLastImportTest extends TestCase
{
    /** @var list<array{int, bool}> profile id and automatic flag of each recorded import */
    private array $imports = [];

    private function createTracker(): AbstractPullOperationTracker
    {
        return new class($this->imports, $this->createStub(HubInterface::class)) extends AbstractPullOperationTracker {
            /**
             * @param list<array{int, bool}> $imports
             */
            public function __construct(private array &$imports, HubInterface $hub)
            {
                parent::__construct(new ArrayAdapter(), $hub);
            }

            protected function getProviderKey(): string
            {
                return 'fake';
            }

            public function recordImport(int $profileId, bool $automatic = false): void
            {
                $this->imports[] = [$profileId, $automatic];
            }
        };
    }

    /**
     * @return iterable<string, array{PullOperationKind, bool}>
     */
    public static function syncKinds(): iterable
    {
        yield 'nightly sync' => [PullOperationKind::SCHEDULED_SYNC, true];
        yield 'sync button (HoYoverse)' => [PullOperationKind::STOKEN_SYNC, false];
        yield 'sync button (Gryphline)' => [PullOperationKind::AUTO_SYNC, false];
        yield 'PowerShell or history link' => [PullOperationKind::POWERSHELL_IMPORT, false];
    }

    #[DataProvider('syncKinds')]
    public function testASyncIsRecordedWhenItsLastBannerEndsAlsoWithoutNewPulls(PullOperationKind $kind, bool $automatic): void
    {
        $tracker = $this->createTracker();
        $id = $tracker->startSyncOperation(7, null, $kind, ['a' => 'Banner A', 'b' => 'Banner B'])['id'];

        $tracker->recordSyncBannerPage($id, 'a', 0, 0, true);
        $tracker->recordSyncBannerPage($id, 'b', 0, 0, false);
        $this->assertSame([], $this->imports);

        $tracker->recordSyncBannerPage($id, 'b', 0, 0, true);
        $this->assertSame([[7, $automatic]], $this->imports);
    }

    public function testASyncCountsWhenOnlySomeBannersFailed(): void
    {
        $tracker = $this->createTracker();
        $id = $tracker->startSyncOperation(7, null, PullOperationKind::SCHEDULED_SYNC, ['a' => 'Banner A', 'b' => 'Banner B'])['id'];

        $tracker->recordSyncBannerPage($id, 'a', 3, 0, true);
        $tracker->failSyncBanner($id, 'b', 'timeout');

        $this->assertSame([[7, true]], $this->imports);
    }

    public function testAFailedOperationIsNotRecorded(): void
    {
        $tracker = $this->createTracker();
        $id = $tracker->startSyncOperation(7, null, PullOperationKind::SCHEDULED_SYNC, ['a' => 'Banner A'])['id'];
        $tracker->failSyncBanner($id, 'a', 'timeout');

        $id = $tracker->startBackupImport(7, 1, 'paimon_moe', 'Paimon.moe', 100)['id'];
        $tracker->updateBackupImportProgress($id, new PullImportProgress('importing', 100, 50, 50, 0));
        $tracker->failOperation($id, 'Invalid file');

        $this->assertSame([], $this->imports);
    }

    public function testAFileImportIsRecordedButTheOfficialSRankHistoryIsNot(): void
    {
        $tracker = $this->createTracker();
        $summary = new PullImportSummary('paimon_moe', 'Paimon.moe', 100, 0, 100);

        $tracker->completeBackupImport($tracker->startBackupImport(7, 1, 'paimon_moe', 'Paimon.moe', 100)['id'], $summary);
        $this->assertSame([[7, false]], $this->imports);

        $tracker->completeBackupImport($tracker->startSRankHistoryImport(7, 1, ['a' => 'Banner A'])['id'], $summary);
        $this->assertCount(1, $this->imports);
    }

    public function testADatabaseErrorDoesNotBreakTheImport(): void
    {
        $repository = $this->createMock(HoyoverseGameProfileRepository::class);
        $repository->expects($this->once())->method('createQueryBuilder')->willThrowException(new \RuntimeException('Database down.'));
        $tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.example.test', null, $repository);

        $operation = $tracker->completeBackupImport($tracker->startBackupImport(7, 1, 'paimon_moe', 'Paimon.moe', 1)['id'], new PullImportSummary('paimon_moe', 'Paimon.moe', 1, 1, 0));

        $this->assertSame('completed', $operation['status'] ?? null);
    }
}
