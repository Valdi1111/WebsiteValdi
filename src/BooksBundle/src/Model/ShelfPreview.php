<?php

namespace App\BooksBundle\Model;

/**
 * What creating a shelf on a folder would do (GET /shelves/preview), as ShelfCreator finds it: nothing is changed.
 */
readonly class ShelfPreview
{
    /**
     * @param list<array{id: ?int, title: ?string, url: string, cover_url: ?string, shelf: ?array{id: ?int, name: ?string}}> $books
     */
    public function __construct(
        /** The folder in its stored form ("/Overlord") */
        public string $path,
        /** Suggested name: the one of the folder */
        public string $name,
        /** Whether no shelf has the suggested name yet */
        public bool   $nameAvailable,
        /** The registered books that will join the shelf, by path; `shelf` is the one they leave for it, if any */
        public array  $books,
        /** .epub files of the folder that are not registered, so they will not join; null when the folder cannot be read */
        public ?int   $unregisteredCount,
    ) {
    }
}
