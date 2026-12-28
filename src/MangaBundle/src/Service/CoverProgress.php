<?php

namespace App\MangaBundle\Service;

/**
 * How far CoverWarmup is with the covers that are missing, for every library.
 *
 * @phpstan-type Covers array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, errors: list<array{id: int, series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends OperationProgress<Covers>
 */
class CoverProgress extends OperationProgress
{
    protected string $key = 'covers';

    protected function blank(): array
    {
        return [
            'total' => 0,
            'processed' => 0,
            'errors' => [],
            'error' => null,
        ];
    }
}
