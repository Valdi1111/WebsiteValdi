<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;

/**
 * How far MetadataRefresher is with the books of a library. Its list has the ids of the books.
 *
 * @extends BookWorkProgress<int>
 */
class MetadataRefreshProgress extends BookWorkProgress
{
    public function of(Library $library): static
    {
        return $this->ofLibrary('metadata', $library);
    }

    public function command(): string
    {
        return 'books:metadata:refresh ' . $this->library()['id'];
    }

    protected function title(): string
    {
        return 'Refresh metadata';
    }

    /** "12 read again" */
    protected function result(array $run): string
    {
        return sprintf('%d read again', $run['processed'] - count($run['errors']));
    }
}
