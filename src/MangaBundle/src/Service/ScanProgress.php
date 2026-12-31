<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Library;

/**
 * The state of the last scan of a library: of() gives the one to read and write, the service itself is of none.
 *
 * @phpstan-type Scan array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, added: int, updated: int, missing: int, errors: list<array{series: string, part: ?string, error: string}>, error: ?string}
 *
 * @extends MangaOperationProgress<Scan>
 */
class ScanProgress extends MangaOperationProgress
{
    public function of(Library $library): static
    {
        return $this->ofLibrary('scan', $library);
    }

    /**
     * For what changes the files or the rows of a library: a scan would undo it, or work on half of it.
     *
     * @throws LibraryConflictException while a scan of the library is waiting or running
     */
    public function assertNoScan(Library $library): void
    {
        if ($this->of($library)->isActive()) {
            throw new LibraryConflictException('A scan of this library is running: try again when it is over.');
        }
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

    protected function title(): string
    {
        return 'Scan';
    }

    /** "120 series: 3 added, 1 missing", where what is added, updated and missing are parts */
    protected function result(array $run): string
    {
        $changes = array_filter(array_intersect_key($run, ['added' => 0, 'updated' => 0, 'missing' => 0]));

        return sprintf('%d series: %s', $run['processed'], $changes === []
            ? 'no changes'
            : implode(', ', array_map(static fn (string $name, int $count): string => "$count $name", array_keys($changes), $changes)));
    }

    protected function details(array $run): array
    {
        return [self::errors($run['errors'])];
    }
}
