<?php

namespace App\BooksBundle\Service\Metadata;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Service\BookWorkProgress;

/**
 * How far ShelfMetadataRefresher is with the shelves of a library. In its state, `unmatched` has the ones without a match at
 * the end, {id, name}, and the `path` of an error is the name of the shelf.
 *
 * `sure`: the series on RanobeDB that an admin gave the shelf (ShelfMatcher::readSeries()). The shelf can have another one
 * when its turn comes.
 *
 * @phpstan-type Item array{shelf: int, replace_locked: bool, sure: ?int}
 *
 * @extends BookWorkProgress<Item>
 */
class ShelfMetadataProgress extends BookWorkProgress
{
    public function of(Library $library): static
    {
        return $this->ofLibrary('shelves', $library);
    }

    public function command(): string
    {
        return 'books:shelves:refresh ' . $this->library()['id'];
    }

    protected function blank(): array
    {
        return ['unmatched' => []] + parent::blank();
    }

    protected function title(): string
    {
        return 'Refresh metadata of the shelves';
    }

    protected function link(): string
    {
        return self::shelvesPath($this->library()['id']);
    }

    /** "12 done, 3 not matched" */
    protected function result(array $run): string
    {
        return $run['processed'] . ' done' . ($run['unmatched'] === [] ? '' : sprintf(', %d not matched', count($run['unmatched'])));
    }

    protected function details(array $run): array
    {
        return [...parent::details($run), $this->shelves('Not matched with a series of MangaBaka (open one to match it)', $run['unmatched'])];
    }
}
