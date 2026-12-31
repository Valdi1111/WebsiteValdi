<?php

namespace App\CoreBundle\MessageHandler\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\ExtractArchiveMessage;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\FileManager\ArchiveExtractor;
use App\CoreBundle\Service\FileManager\ExtractProgress;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Does an "Extract" of a file manager on the worker of "files_async". Why one failed is in the panel.
 */
#[AsMessageHandler]
final readonly class ExtractArchiveMessageHandler
{
    public function __construct(
        private ArchiveExtractor $extractor,
        private ExtractProgress  $extractions,
        private ActivityLog      $activityLog,
    ) {
    }

    public function __invoke(ExtractArchiveMessage $message): void
    {
        $progress = $this->extractions->of($message);
        $run = $progress->get();
        if ($run === null) {
            // As in PasteFilesMessageHandler: the worker was killed during it, and it is not wanted any more
            $this->extractor->clean($message);

            return;
        }
        // Or it was stopped while it waited
        if ($run['status'] !== 'queued' || $this->activityLog->isStopping($message->site, $message->id)) {
            return;
        }

        $run = $progress->start();
        try {
            $folder = $this->extractor->extract($message, function (int $written, int $total) use ($message, $progress, &$run): bool {
                if ($this->activityLog->isStopping($message->site, $message->id)) {
                    return false;
                }
                // Not at each file: an archive can have thousands of small ones
                if ($total !== $run['total'] || $written - $run['processed'] >= $total / 100) {
                    $run = $progress->save(['processed' => $written, 'total' => $total] + $run);
                }

                return true;
            });
            $progress->save(($folder === null
                ? ['status' => 'stopped']
                : ['status' => 'completed', 'processed' => $run['total'], 'folder' => $folder]) + $run);
        } catch (FileManagerException $e) {
            $progress->save(['status' => 'failed', 'error' => $e->getMessage()] + $run);
        }
    }
}
