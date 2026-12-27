<?php

namespace App\MangaBundle\Service;

/**
 * The state of the last scan.
 *
 * @phpstan-type Scan array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, added: int, updated: int, missing: int, errors: list<array{series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends OperationProgress<Scan>
 */
class ScanProgress extends OperationProgress
{
    protected const string KEY = 'scan';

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
