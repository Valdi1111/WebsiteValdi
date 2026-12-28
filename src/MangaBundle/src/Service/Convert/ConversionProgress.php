<?php

namespace App\MangaBundle\Service\Convert;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Service\OperationProgress;

/**
 * The state of the last conversion of .cbr files of a library: of() gives the one to read and write.
 *
 * @phpstan-type Conversion array{id: string, status: 'queued'|'running'|'completed'|'failed', total: int, processed: int, errors: list<array{series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends OperationProgress<Conversion>
 */
class ConversionProgress extends OperationProgress
{
    /** A large file takes minutes, and between two of them the worker does its other tasks */
    protected const int RUNNING_TTL = 3600;

    public function of(Library $library): static
    {
        $progress = clone $this;
        $progress->key = 'conversion.' . $library->getId();

        return $progress;
    }

    protected function blank(): array
    {
        return ['total' => 0, 'processed' => 0, 'errors' => [], 'error' => null];
    }
}
