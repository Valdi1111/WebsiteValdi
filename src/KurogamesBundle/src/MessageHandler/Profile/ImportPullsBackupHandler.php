<?php

namespace App\KurogamesBundle\MessageHandler\Profile;

use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use App\KurogamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\Pull\PullBackupImportService;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Imports an uploaded backup file in the background, reporting on its operation.
 *
 * A closed operation is left alone: an import that stopped responding is closed so that a new one can start
 * (PullOperationTracker::getActiveOperationForProfile()), and a message of the closed import consumed later must not
 * reopen it nor import beside the new one.
 */
#[AsMessageHandler]
class ImportPullsBackupHandler
{
    private const int MAX_LOCK_RETRIES = 20;
    private const int LOCK_RETRY_DELAY_MS = 3000;

    public function __construct(
        private readonly KurogamesGameProfileRepository $gameProfileRepository,
        private readonly PullBackupImportService $importService,
        private readonly PullOperationTracker $operationTracker,
        private readonly MessageBusInterface $bus,
        #[Target('kurogames.ww')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ImportPullsBackupMessage $message): void
    {
        $operationId = $message->getOperationId();
        $filePath = $message->getFilePath();
        $requeued = false;

        try {
            if ($this->operationTracker->isClosed($operationId)) {
                $this->logger->notice('Pull import skipped: its operation is closed.', ['operation_id' => $operationId, 'profile_id' => $message->getGameProfileId()]);

                return;
            }

            $profile = $this->gameProfileRepository->find($message->getGameProfileId());
            if (null === $profile) {
                $this->operationTracker->failOperation($operationId, \sprintf('Game profile #%d not found.', $message->getGameProfileId()));

                return;
            }

            if (!is_file($filePath)) {
                $this->operationTracker->failOperation($operationId, 'The uploaded file is no longer available. Please upload it again.');

                return;
            }

            $summary = $this->importService->import(
                profile: $profile,
                importerKey: $message->getImporterKey(),
                filePath: $filePath,
                onProgress: function (PullImportProgress $progress) use ($operationId): void {
                    $this->operationTracker->updateBackupImportProgress($operationId, $progress);
                },
            );

            $this->operationTracker->completeBackupImport($operationId, $summary);

            $this->logger->info(\sprintf(
                'Pull import [%s] completed for profile #%d: total=%d, imported=%d, skipped=%d.',
                $message->getImporterKey(),
                $message->getGameProfileId(),
                $summary->total,
                $summary->imported,
                $summary->skipped,
            ));
        } catch (PullProfileLockedException $e) {
            if ($message->getLockAttempt() < self::MAX_LOCK_RETRIES) {
                $requeued = true;
                $this->bus->dispatch(
                    new ImportPullsBackupMessage(
                        operationId: $operationId,
                        gameProfileId: $message->getGameProfileId(),
                        importerKey: $message->getImporterKey(),
                        filePath: $filePath,
                        deleteFileAfter: $message->shouldDeleteFileAfter(),
                        lockAttempt: $message->getLockAttempt() + 1,
                    ),
                    [new DelayStamp(self::LOCK_RETRY_DELAY_MS)]
                );

                return;
            }

            $this->operationTracker->failOperation($operationId, 'Another pull operation is running for this profile. Try again in a moment.');
            $this->logger->warning('Pull import timed out waiting for the profile lock.', [
                'operation_id' => $operationId,
                'profile_id' => $message->getGameProfileId(),
                'importer' => $message->getImporterKey(),
            ]);
        } catch (\Throwable $e) {
            $this->operationTracker->failOperation($operationId, PullOperationTracker::describeFailure($e));
            $this->logger->error('Pull import failed.', [
                'operation_id' => $operationId,
                'profile_id' => $message->getGameProfileId(),
                'importer' => $message->getImporterKey(),
                'exception_class' => $e::class,
                'exception' => $e,
            ]);
        } finally {
            if (!$requeued && $message->shouldDeleteFileAfter() && is_file($filePath)) {
                @unlink($filePath);
            }
        }
    }
}
