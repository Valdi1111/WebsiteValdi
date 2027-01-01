<?php

namespace App\Tests\PerfectworldBundle\MessageHandler\Profile;

use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use App\PerfectworldBundle\Message\Profile\ImportPullsBackupMessage;
use App\PerfectworldBundle\MessageHandler\Profile\ImportPullsBackupHandler;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use App\PerfectworldBundle\Service\Pull\PullBackupImportService;
use App\PerfectworldBundle\Service\Pull\PullOperationTracker;
use App\GamesBundle\Exception\PullImportFailedException;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\GamesBundle\Model\Pull\PullImportSummary;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;

/**
 * The queued import: progress and end reported to the tracker, uploaded files always deleted.
 */
class ImportPullsBackupHandlerTest extends TestCase
{
    private PullOperationTracker $tracker;
    private string $file;

    protected function setUp(): void
    {
        $this->tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test');
        $this->file = (string) tempnam(sys_get_temp_dir(), 'valdi_nte_handler_');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function handler(?PerfectworldGameProfile $profile, PullBackupImportService $importService): ImportPullsBackupHandler
    {
        $profiles = $this->createStub(PerfectworldGameProfileRepository::class);
        $profiles->method('find')->willReturn($profile);

        return new ImportPullsBackupHandler($profiles, $importService, $this->tracker, new NullLogger());
    }

    /**
     * @return array{string, ImportPullsBackupMessage}
     */
    private function message(): array
    {
        $operation = $this->tracker->startBackupImport(5, 1, 'nte_exporter', 'nte-exporter (JSON)', 3);

        return [$operation['id'], new ImportPullsBackupMessage($operation['id'], 5, 'nte_exporter', [$this->file])];
    }

    public function testACompletedImportIsReportedAndTheFileDeleted(): void
    {
        $profile = new PerfectworldGameProfile();
        $importService = $this->createMock(PullBackupImportService::class);
        $importService->expects($this->once())->method('import')
            ->with($profile, 'nte_exporter', [$this->file])
            ->willReturnCallback(static function (PerfectworldGameProfile $profile, string $importer, array $files, callable $onProgress): PullImportSummary {
                $onProgress(new PullImportProgress('importing', 3, 1, 1, 0, [], 0));

                return new PullImportSummary('nte_exporter', 'nte-exporter (JSON)', 3, 2, 1, ['note'], false, 0);
            });
        [$operationId, $message] = $this->message();

        ($this->handler($profile, $importService))($message);

        $operation = $this->tracker->getOperation($operationId);
        self::assertSame('completed', $operation['status']);
        self::assertSame(2, $operation['imported']);
        self::assertSame(1, $operation['skipped']);
        self::assertSame(['note'], $operation['warnings']);
        self::assertFileDoesNotExist($this->file);
    }

    public function testALockedProfileFailsTheOperation(): void
    {
        $importService = $this->createStub(PullBackupImportService::class);
        $importService->method('import')->willThrowException(new PullProfileLockedException('locked'));
        [$operationId, $message] = $this->message();

        ($this->handler(new PerfectworldGameProfile(), $importService))($message);

        $operation = $this->tracker->getOperation($operationId);
        self::assertSame('failed', $operation['status']);
        self::assertSame('Another pull operation is running for this profile. Try again in a moment.', $operation['error']);
        self::assertFileDoesNotExist($this->file);
    }

    public function testAMissingProfileFailsTheOperation(): void
    {
        $importService = $this->createMock(PullBackupImportService::class);
        $importService->expects($this->never())->method('import');
        [$operationId, $message] = $this->message();

        ($this->handler(null, $importService))($message);

        self::assertSame('Game profile #5 not found.', $this->tracker->getOperation($operationId)['error']);
        self::assertFileDoesNotExist($this->file);
    }

    public function testAFailedImportReportsItsMessage(): void
    {
        $importService = $this->createStub(PullBackupImportService::class);
        $importService->method('import')->willThrowException(new PullImportFailedException('Limited board: The records are not sorted newest first'));
        [$operationId, $message] = $this->message();

        ($this->handler(new PerfectworldGameProfile(), $importService))($message);

        self::assertSame('Limited board: The records are not sorted newest first', $this->tracker->getOperation($operationId)['error']);
    }

    public function testATechnicalErrorIsNotShown(): void
    {
        $importService = $this->createStub(PullBackupImportService::class);
        $importService->method('import')->willThrowException(new \RuntimeException('SQLSTATE[HY000]: General error'));
        [$operationId, $message] = $this->message();

        ($this->handler(new PerfectworldGameProfile(), $importService))($message);

        self::assertSame('Unexpected error during the import.', $this->tracker->getOperation($operationId)['error']);
    }

    /**
     * An import closed because it stopped responding, whose message is consumed later.
     */
    public function testAClosedOperationImportsNothing(): void
    {
        $importService = $this->createMock(PullBackupImportService::class);
        $importService->expects($this->never())->method('import');
        [$operationId, $message] = $this->message();
        $this->tracker->failOperation($operationId, PullOperationTracker::STALE_MESSAGE);

        ($this->handler(new PerfectworldGameProfile(), $importService))($message);

        self::assertSame('failed', $this->tracker->getOperation($operationId)['status']);
        self::assertFileDoesNotExist($this->file);
    }
}
