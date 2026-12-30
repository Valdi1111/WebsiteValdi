<?php

namespace App\MangaBundle\Service\Release;

use App\MangaBundle\Service\MangaOperationProgress;

/**
 * The state of the last check for new volumes.
 *
 * @phpstan-type Check array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, unlinked: list<array{id: int, library_id: int, title: string}>, errors: list<array{id: int, library_id: int, title: string}>, error: ?string}
 *
 * @extends MangaOperationProgress<Check>
 */
class ReleaseCheckProgress extends MangaOperationProgress
{
    protected string $key = 'releases';

    protected function blank(): array
    {
        return [
            'total' => 0,
            'processed' => 0,
            'unlinked' => [],
            'errors' => [],
            'error' => null,
        ];
    }

    protected function title(): string
    {
        return 'New volumes';
    }

    /** "100 series checked, 3 not matched" */
    protected function result(array $run): string
    {
        return sprintf('%d series checked', $run['processed']) . ($run['unlinked'] === [] ? '' : sprintf(', %d not matched', count($run['unlinked'])));
    }

    protected function details(array $run): array
    {
        return [
            self::series('Not matched with a series of MangaBaka', $run['unlinked']),
            self::series('MangaBaka answered with an error, try again later', $run['errors']),
        ];
    }
}
