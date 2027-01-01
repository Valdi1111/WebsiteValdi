<?php

namespace App\Tests\GamesBundle\Service;

use App\ElementagamesBundle\Service\Pull\PullOperationTracker as ElementagamesTracker;
use App\GamesBundle\Exception\PullImportFailedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullOperationKind;
use App\GamesBundle\Service\AbstractPullOperationTracker;
use App\GryphlineBundle\Exception\SkportApiException;
use App\GryphlineBundle\Service\Pull\PullOperationTracker as GryphlineTracker;
use App\HoyoverseBundle\Exception\HoyolabException;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker as HoyoverseTracker;
use App\KurogamesBundle\Service\Pull\PullOperationTracker as KurogamesTracker;
use App\PerfectworldBundle\Service\Pull\PullOperationTracker as PerfectworldTracker;
use Doctrine\ORM\ORMInvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mercure\HubInterface;

/**
 * The same rules for every provider: an import that stopped is closed and does not block a new one, and only the errors
 * written for the user are shown.
 */
class PullOperationTrackerStaleTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock();
    }

    /**
     * @return iterable<string, array{class-string<AbstractPullOperationTracker>}>
     */
    public static function trackers(): iterable
    {
        yield 'HoYoverse' => [HoyoverseTracker::class];
        yield 'Gryphline' => [GryphlineTracker::class];
        yield 'Perfect World' => [PerfectworldTracker::class];
        yield 'Elementa Games' => [ElementagamesTracker::class];
        yield 'Kuro Games' => [KurogamesTracker::class];
    }

    /**
     * @param class-string<AbstractPullOperationTracker> $class
     */
    private function createTracker(string $class): AbstractPullOperationTracker
    {
        return new $class(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test', clock: $this->clock);
    }

    /**
     * @param class-string<AbstractPullOperationTracker> $class
     */
    #[DataProvider('trackers')]
    public function testAnImportThatStoppedIsClosedAfterFiveMinutes(string $class): void
    {
        $tracker = $this->createTracker($class);
        $id = $tracker->startBackupImport(5, 1, 'backup', 'Backup', 10)['id'];
        $tracker->updateBackupImportProgress($id, new PullImportProgress('importing', 10, 5, 5, 0));

        $this->clock->modify('+4 minutes');
        $this->assertTrue($tracker->hasActiveBackupImport(5));
        $this->assertFalse($tracker->isClosed($id));

        $this->clock->modify('+2 minutes');
        $this->assertFalse($tracker->hasActiveBackupImport(5));
        $this->assertTrue($tracker->isClosed($id));
        $operation = $tracker->getOperation($id);
        $this->assertSame(['failed', AbstractPullOperationTracker::STALE_MESSAGE], [$operation['status'], $operation['error']]);
    }

    /**
     * The pages of a sync wait for their turn in the queue, and a failed one is tried again minutes later.
     */
    public function testASyncThatWaitsInTheQueueStaysOpen(): void
    {
        $tracker = $this->createTracker(HoyoverseTracker::class);

        foreach ([PullOperationKind::SCHEDULED_SYNC, PullOperationKind::STOKEN_SYNC, PullOperationKind::POWERSHELL_IMPORT] as $kind) {
            $id = $tracker->startSyncOperation(5, 1, $kind, ['301' => 'Character Event'])['id'];
            $this->clock->modify('+30 minutes');

            $this->assertSame($id, $tracker->getActiveOperationForProfile(5)['id'] ?? null, $kind->value);
        }
    }

    /**
     * A message that waited for longer than the hour of the operation (no worker running) still imports its file.
     */
    public function testAnOperationThatIsNoLongerStoredIsNotClosed(): void
    {
        $this->assertFalse($this->createTracker(HoyoverseTracker::class)->isClosed('00000000-0000-4000-8000-000000000000'));
    }

    /**
     * @param class-string<AbstractPullOperationTracker> $class
     */
    #[DataProvider('trackers')]
    public function testOnlyTheErrorsWrittenForTheUserAreShown(string $class): void
    {
        $this->assertSame('This is not a backup file.', $class::describeFailure(new \InvalidArgumentException('This is not a backup file.')));
        $this->assertSame('Standard: aborted.', $class::describeFailure(new PullImportFailedException('Standard: aborted.')));

        foreach ([
            new \RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'),
            new ORMInvalidArgumentException('A new entity was found through the relationship App\Entity#pulls'),
            new \TypeError('Argument #1 ($profile) must be of type GameProfile'),
        ] as $error) {
            $this->assertSame('Unexpected error during the import.', $class::describeFailure($error));
        }
    }

    public function testTheAnswersOfTheProviderApiAreShown(): void
    {
        $this->assertSame('API returned error retcode [-100]: Please login', HoyoverseTracker::describeFailure(new HoyolabException('API returned error retcode [-100]: Please login')));
        $this->assertSame('Endfield gacha API error: Token expired', GryphlineTracker::describeFailure(new SkportApiException('Endfield gacha API error: Token expired')));
    }
}
