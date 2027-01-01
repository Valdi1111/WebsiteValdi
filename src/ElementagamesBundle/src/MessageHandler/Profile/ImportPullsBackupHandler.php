<?php

namespace App\ElementagamesBundle\MessageHandler\Profile;

use App\ElementagamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\ElementagamesBundle\Service\Pull\PullBackupImportService;
use App\ElementagamesBundle\Service\Pull\PullOperationTracker;
use App\GamesBundle\Exception\PullProfileLockedException;
use App\GamesBundle\Model\Pull\PullImportProgress;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs a queued pull import (transport elementagames_pulls) and reports it through the operation tracker. The
 * uploaded files are deleted whatever happens.
 */
#[AsMessageHandler]
class ImportPullsBackupHandler
{
    public function __construct(
        private readonly ElementagamesGameProfileRepository $gameProfileRepository,
        private readonly PullBackupImportService $importService,
        private readonly PullOperationTracker $operationTracker,
        #[Target('elementagames')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ImportPullsBackupMessage $message): void
    {
        $operationId = $message->getOperationId();

        try {
            if ($this->operationTracker->isClosed($operationId)) {
                $this->logger->notice('Pull import skipped: its operation is closed.', ['operation_id' => $operationId, 'profile_id' => $message->getGameProfileId()]);

                return;
            }

            $profile = $this->gameProfileRepository->find($message->getGameProfileId());
            if ($profile === null) {
                $this->operationTracker->failOperation($operationId, sprintf('Game profile #%d not found.', $message->getGameProfileId()));

                return;
            }

            foreach ($message->getFilePaths() as $filePath) {
                if (!is_file($filePath)) {
                    $this->operationTracker->failOperation($operationId, 'The uploaded file is no longer available. Please upload it again.');

                    return;
                }
            }

            $summary = $this->importService->import(
                profile: $profile,
                importerKey: $message->getImporterKey(),
                filePaths: $message->getFilePaths(),
                onProgress: function (PullImportProgress $progress) use ($operationId): void {
                    $this->operationTracker->updateBackupImportProgress($operationId, $progress);
                },
            );

            $this->operationTracker->completeBackupImport($operationId, $summary);

            $this->logger->info(sprintf(
                'Pull import [%s] completed for profile #%d: total=%d, imported=%d, updated=%d, skipped=%d.',
                $message->getImporterKey(),
                $message->getGameProfileId(),
                $summary->total,
                $summary->imported,
                $summary->updated,
                $summary->skipped,
            ));
        } catch (PullProfileLockedException) {
            $this->operationTracker->failOperation($operationId, 'Another pull operation is running for this profile. Try again in a moment.');
        } catch (\Throwable $e) {
            $this->operationTracker->failOperation($operationId, PullOperationTracker::describeFailure($e));
            $this->logger->error('Pull import failed.', [
                'operation_id' => $operationId,
                'profile_id' => $message->getGameProfileId(),
                'importer' => $message->getImporterKey(),
                'exception' => $e,
            ]);
        } finally {
            foreach ($message->getFilePaths() as $filePath) {
                if (is_file($filePath)) {
                    @unlink($filePath);
                }
            }
        }
    }
}
