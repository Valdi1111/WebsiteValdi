<?php

namespace App\MangaBundle\Service\Release;

use App\MangaBundle\Service\OperationProgress;

/**
 * The state of the last check for new volumes.
 *
 * @phpstan-type Check array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, unlinked: list<array{id: int, library_id: int, title: string}>, errors: list<array{id: int, library_id: int, title: string}>, error: ?string}
 *
 * @extends OperationProgress<Check>
 */
class ReleaseCheckProgress extends OperationProgress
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
}
