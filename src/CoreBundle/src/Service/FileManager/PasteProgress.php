<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Message\FileManager\PasteFilesMessage;

/**
 * How far a "Paste" of the worker is.
 *
 * @phpstan-type Paste array{id: string, status: 'queued'|'running'|'completed'|'failed'|'stopped', queued_at: string, started_at: ?string, ended_at: ?string, processed: int, total: int, pasted: int, errors: list<array{file: string, error: string}>, error: ?string}
 *
 * @extends FilesOperationProgress<PasteFilesMessage, Paste>
 */
class PasteProgress extends FilesOperationProgress
{
    protected function blank(): array
    {
        return ['processed' => 0, 'total' => array_sum($this->operation->files), 'pasted' => 0, 'errors' => [], 'error' => null];
    }

    protected function title(): string
    {
        $count = count($this->operation->files);

        return sprintf('%s %d %s', $this->operation->move ? 'Move' : 'Copy', $count, $count === 1 ? 'file' : 'files');
    }

    protected function link(): string
    {
        return $this->page($this->operation->to);
    }

    protected function pages(): array
    {
        $folders = $this->operation->move ? array_map(dirname(...), array_keys($this->operation->files)) : [];

        return array_values(array_unique([$this->link(), ...array_map($this->page(...), $folders)]));
    }

    protected function result(array $run): ?string
    {
        $count = count($this->operation->files);

        return $run['pasted'] === $count ? null : sprintf('%d of %d %s', $run['pasted'], $count, $this->operation->move ? 'moved' : 'copied');
    }

    protected function details(array $run): array
    {
        return [['title' => 'Errors', 'items' => array_map(static fn (array $error): array => ['text' => $error['file'] . ': ' . $error['error'], 'link' => null], $run['errors'])]];
    }
}
