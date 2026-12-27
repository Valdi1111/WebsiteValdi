<?php

namespace App\MangaBundle\Service;

use App\MangaBundle\Entity\Library;

/**
 * The state of the last scan of a library: of() gives the one to read and write, the service itself is of none.
 *
 * @phpstan-type Scan array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, added: int, updated: int, missing: int, errors: list<array{series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends OperationProgress<Scan>
 */
class ScanProgress extends OperationProgress
{
    public function of(Library $library): static
    {
        $progress = clone $this;
        $progress->key = 'scan.' . $library->getId();

        return $progress;
    }

    protected function blank(): array
    {
        return [
            'total' => 0,
            'processed' => 0,
            'added' => 0,
            'updated' => 0,
            'missing' => 0,
            'errors' => [],
            'error' => null,
        ];
    }
}
