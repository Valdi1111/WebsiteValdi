<?php

namespace App\MangaBundle\Service;

/**
 * How far CoverWarmup is with the covers that are missing, for every library.
 *
 * @phpstan-type Covers array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, errors: list<array{id: int, series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends MangaOperationProgress<Covers>
 */
class CoverProgress extends MangaOperationProgress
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

    protected function title(): string
    {
        return 'Covers';
    }

    /** "40 made" */
    protected function result(array $run): string
    {
        return sprintf('%d made', $run['processed'] - count($run['errors']));
    }

    protected function details(array $run): array
    {
        return [self::errors($run['errors'])];
    }
}
