<?php

namespace App\BooksBundle\Service;

/**
 * How far CoverWarmup is with the images of the covers that are missing, for every library.
 *
 * @phpstan-type Covers array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, errors: list<array{id: int, path: string, library_id: ?int, shelf_id: ?int, error: string}>, error: ?string}
 *
 * @extends BooksOperationProgress<Covers>
 */
class CoverProgress extends BooksOperationProgress
{
    protected string $key = 'covers';

    protected function blank(): array
    {
        return ['total' => 0, 'processed' => 0, 'errors' => [], 'error' => null];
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

    /**
     * Each book with the page of its shelf, where an admin can read it again or delete it.
     */
    protected function details(array $run): array
    {
        return [['title' => 'Errors', 'items' => array_map(static fn (array $error): array => [
            'text' => $error['path'] . ': ' . $error['error'],
            'link' => $error['library_id'] === null ? null : self::shelvesPath($error['library_id']) . '/' . ($error['shelf_id'] ?? 'none'),
        ], $run['errors'])]];
    }
}
