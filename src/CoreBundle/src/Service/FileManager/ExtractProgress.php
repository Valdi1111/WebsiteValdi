<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Message\FileManager\ExtractArchiveMessage;
use Symfony\Component\Filesystem\Path;

/**
 * How far the extraction of an archive is. The worker counts the total when it opens the archive, and `folder` is the
 * one to open once it is over (ArchiveExtractor::extract()).
 *
 * @phpstan-type Extraction array{id: string, status: 'queued'|'running'|'completed'|'failed'|'stopped', queued_at: string, started_at: ?string, ended_at: ?string, processed: int, total: int, folder: ?string, error: ?string}
 *
 * @extends FilesOperationProgress<ExtractArchiveMessage, Extraction>
 */
class ExtractProgress extends FilesOperationProgress
{
    protected function blank(): array
    {
        return ['processed' => 0, 'total' => 0, 'folder' => null, 'error' => null];
    }

    protected function title(): string
    {
        return 'Extract ' . basename($this->operation->archive);
    }

    protected function link(): string
    {
        return $this->page($this->get()['folder'] ?? Path::getDirectory($this->operation->archive));
    }

    protected function pages(): array
    {
        return [$this->page(Path::getDirectory($this->operation->archive))];
    }
}
