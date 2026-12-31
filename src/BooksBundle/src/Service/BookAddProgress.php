<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;

/**
 * How far BookAdder is with the files chosen for a library. Each item of its list has the path of a file, and the id of
 * the user who asked for it.
 *
 * @extends BookWorkProgress<array{path: string, user: int}>
 */
class BookAddProgress extends BookWorkProgress
{
    public function of(Library $library): static
    {
        return $this->ofLibrary('add', $library);
    }

    public function command(): string
    {
        return 'books:add ' . $this->library()['id'];
    }

    protected function title(): string
    {
        return 'Add books';
    }

    /** "12 added" */
    protected function result(array $run): string
    {
        return sprintf('%d added', $run['processed'] - count($run['errors']));
    }
}
