<?php

namespace App\CoreBundle\MessageHandler\FileManager;

use App\CoreBundle\Exception\FileManagerException;
use App\CoreBundle\Message\FileManager\PasteFilesMessage;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\FileManager\FileMover;
use App\CoreBundle\Service\FileManager\PasteProgress;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Does a "Paste" of a file manager on the worker of "files_async", one file after the other. A file that cannot be copied
 * is in the errors of the run, and does not stop the others.
 */
#[AsMessageHandler]
final readonly class PasteFilesMessageHandler
{
    public function __construct(
        private FileMover     $mover,
        private PasteProgress $pastes,
        private ActivityLog   $activityLog,
    ) {
    }

    public function __invoke(PasteFilesMessage $paste): void
    {
        $progress = $this->pastes->of($paste);
        $run = $progress->get();
        if ($run === null) {
            // The worker was killed during it, and the queue gives its message again. The panel said "Interrupted" long
            // ago: what was not copied is not wanted any more
            $this->mover->clean($paste);

            return;
        }
        // Or it was stopped while it waited
        if ($run['status'] !== 'queued' || $this->activityLog->isStopping($paste->site, $paste->id)) {
            return;
        }

        $run = $progress->start();
        $status = 'completed';
        foreach ($paste->files as $path => $size) {
            $before = $run['processed'];
            try {
                $isDone = $this->mover->copy($paste, $path, function (int $copied) use ($paste, $progress, &$run, $before, $size): bool {
                    if ($this->activityLog->isStopping($paste->site, $paste->id)) {
                        return false;
                    }
                    if ($copied > 0) {
                        // It can have become larger since the request: the bar never goes back
                        $run = $progress->save(['processed' => $before + min($copied, $size)] + $run);
                    }

                    return true;
                });
                if (!$isDone) {
                    $status = 'stopped';
                    break;
                }
                ++$run['pasted'];
            } catch (FileManagerException $e) {
                if ($e->getStatusCode() === Response::HTTP_SERVICE_UNAVAILABLE) {
                    $progress->save(['status' => 'failed', 'error' => $e->getMessage()] + $run);

                    return;
                }
                $run['errors'][] = ['file' => $path, 'error' => $e->getMessage()];
            }
            $run = $progress->save(['processed' => $before + $size] + $run);
        }
        $progress->save(['status' => $status] + $run);
    }
}
