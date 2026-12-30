<?php

namespace App\MangaBundle\Service\Convert;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Service\MangaOperationProgress;

/**
 * The state of the last conversion of .cbr files of a library: of() gives the one to read and write.
 *
 * @phpstan-type Conversion array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, errors: list<array{series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends MangaOperationProgress<Conversion>
 */
class ConversionProgress extends MangaOperationProgress
{
    /** A large file takes minutes, and between two of them the worker does its other tasks */
    protected const int RUNNING_TTL = 3600;

    public function of(Library $library): static
    {
        return $this->ofLibrary('conversion', $library);
    }

    protected function blank(): array
    {
        return ['total' => 0, 'processed' => 0, 'errors' => [], 'error' => null];
    }

    protected function title(): string
    {
        return 'Conversion to CBZ';
    }

    /** "3 converted" */
    protected function result(array $run): string
    {
        return sprintf('%d converted', $run['processed'] - count($run['errors']));
    }

    protected function details(array $run): array
    {
        return [self::errors($run['errors'])];
    }
}
