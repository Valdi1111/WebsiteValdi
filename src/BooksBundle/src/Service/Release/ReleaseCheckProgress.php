<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Service\BooksOperationProgress;

/**
 * The state of the last check for new volumes of a library: of() gives the one to read and write, the service itself is of
 * none.
 *
 * @phpstan-type Check array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string, total: int, processed: int, with_new: int, unlinked: list<array{id: int, name: string}>, errors: list<array{id: int, name: string}>, error: ?string}
 *
 * @extends BooksOperationProgress<Check>
 */
class ReleaseCheckProgress extends BooksOperationProgress
{
    public function of(Library $library): static
    {
        return $this->ofLibrary('releases', $library);
    }

    protected function blank(): array
    {
        return [
            'total' => 0,
            'processed' => 0,
            'with_new' => 0,
            'unlinked' => [],
            'errors' => [],
            'error' => null,
        ];
    }

    protected function title(): string
    {
        return 'New volumes';
    }

    protected function link(): string
    {
        return self::shelvesPath($this->library()['id']);
    }

    /** "40 shelves checked, 3 with new volumes, 2 without a series" */
    protected function result(array $run): string
    {
        $counts = array_filter(['with new volumes' => $run['with_new'], 'without a series' => count($run['unlinked'])]);

        return implode(', ', [
            sprintf('%d %s checked', $run['processed'], $run['processed'] === 1 ? 'shelf' : 'shelves'),
            ...array_map(static fn (string $what, int $count): string => "$count $what", array_keys($counts), $counts),
        ]);
    }

    protected function details(array $run): array
    {
        return [
            $this->shelves('No series found on RanobeDB, set it in "Edit"', $run['unlinked']),
            $this->shelves('RanobeDB answered with an error, try again later', $run['errors']),
        ];
    }

    /**
     * @param list<array{id: int, name: string}> $shelves each with a link to its page
     *
     * @return array{title: string, items: list<array{text: string, link: string}>}
     */
    private function shelves(string $title, array $shelves): array
    {
        return ['title' => $title, 'items' => array_map(fn (array $shelf): array => [
            'text' => $shelf['name'],
            'link' => $this->link() . '/' . $shelf['id'],
        ], $shelves)];
    }
}
