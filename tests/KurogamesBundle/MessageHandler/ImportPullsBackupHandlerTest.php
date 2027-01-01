<?php

namespace App\Tests\KurogamesBundle\MessageHandler;

use App\GamesBundle\Model\Pull\PullImportSummary;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\GamesBundle\Exception\PullImportFailedException;
use App\KurogamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\KurogamesBundle\MessageHandler\Profile\ImportPullsBackupHandler;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Pull\PullBackupImportService;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use Doctrine\ORM\ORMInvalidArgumentException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the user reads when a backup import fails, and what happens to a message whose operation was closed.
 */
#[AllowMockObjectsWithoutExpectations]
class ImportPullsBackupHandlerTest extends TestCase
{
    private const int PROFILE_ID = 7;

    private PullOperationTracker $tracker;
    private string $filePath;
    private int $imports = 0;

    protected function setUp(): void
    {
        $this->tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test');
        $this->filePath = sys_get_temp_dir().'/valdi_kuro_backup_test_'.bin2hex(random_bytes(6)).'.json';
        file_put_contents($this->filePath, '{}');
    }

    protected function tearDown(): void
    {
        @unlink($this->filePath);
    }

    private function createHandler(?\Throwable $failure = null): ImportPullsBackupHandler
    {
        $profile = new KurogamesGameProfile();
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, self::PROFILE_ID);
        $repository = $this->createStub(KurogamesGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);

        $service = $this->createStub(PullBackupImportService::class);
        $service->method('import')->willReturnCallback(function () use ($failure): PullImportSummary {
            ++$this->imports;

            return null !== $failure ? throw $failure : new PullImportSummary(importerKey: 'wuwatracker', importerLabel: 'wuwatracker.com', total: 3, imported: 2, skipped: 1);
        });

        return new ImportPullsBackupHandler($repository, $service, $this->tracker, $this->createStub(MessageBusInterface::class), new NullLogger());
    }

    private function startOperation(): string
    {
        return (string) $this->tracker->startBackupImport(self::PROFILE_ID, 1, 'wuwatracker', 'wuwatracker.com', 3)['id'];
    }

    private function message(string $operationId): ImportPullsBackupMessage
    {
        return new ImportPullsBackupMessage($operationId, self::PROFILE_ID, 'wuwatracker', $this->filePath);
    }

    public function testImportsTheFileThenDeletesIt(): void
    {
        $operationId = $this->startOperation();

        $this->createHandler()($this->message($operationId));

        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame(['completed', 2, 1], [$operation['status'], $operation['imported'], $operation['skipped']]);
        $this->assertFileDoesNotExist($this->filePath);
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function failures(): iterable
    {
        yield 'file refused by the importer' => [new \InvalidArgumentException('This is not a wuwatracker export.'), 'This is not a wuwatracker export.'];
        yield 'every banner failed' => [new PullImportFailedException('Featured Resonator Convene: import aborted for this banner.'), 'Featured Resonator Convene: import aborted for this banner.'];
        yield 'database error' => [new \RuntimeException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away at /var/www/secret/path.php'), 'Unexpected error during the import.'];
        yield 'doctrine argument error' => [new ORMInvalidArgumentException('A new entity was found through the relationship App\Entity#pulls'), 'Unexpected error during the import.'];
        yield 'php error' => [new \TypeError('Argument #1 ($profile) must be of type KurogamesGameProfile'), 'Unexpected error during the import.'];
    }

    /**
     * Only the messages written for the user reach the operation: a raw error text may quote paths or queries.
     */
    #[DataProvider('failures')]
    public function testOnlyDomainMessagesAreShownToTheUser(\Throwable $failure, string $expected): void
    {
        $operationId = $this->startOperation();

        // Never rethrown
        $this->createHandler($failure)($this->message($operationId));

        $operation = $this->tracker->getOperation($operationId);
        $this->assertSame(['failed', $expected], [$operation['status'], $operation['error']]);
        $this->assertFileDoesNotExist($this->filePath);
    }

    /**
     * The controller closed this import as dead and may have started another: a late message must neither reopen
     * the closed operation nor import beside the new one.
     */
    public function testAMessageOfAClosedOperationImportsNothing(): void
    {
        $operationId = $this->startOperation();
        $this->tracker->failOperation($operationId, PullOperationTracker::STALE_MESSAGE);
        $newer = $this->startOperation();

        $this->createHandler()($this->message($operationId));

        $this->assertSame(0, $this->imports);
        $this->assertSame(['failed', PullOperationTracker::STALE_MESSAGE], [$this->tracker->getOperation($operationId)['status'], $this->tracker->getOperation($operationId)['error']]);
        $this->assertSame($newer, $this->tracker->getActiveOperationForProfile(self::PROFILE_ID)['id'], 'The new import stays the one of the profile');
        $this->assertFileDoesNotExist($this->filePath, 'The upload of the closed import is removed');
    }

    /**
     * The operation lasts an hour in the cache, and the message can wait for longer when no worker runs.
     */
    public function testAMessageWhoseOperationIsNoLongerStoredStillImports(): void
    {
        $this->createHandler()($this->message('00000000-0000-4000-8000-000000000000'));

        $this->assertSame(1, $this->imports);
        $this->assertFileDoesNotExist($this->filePath);
    }
}
