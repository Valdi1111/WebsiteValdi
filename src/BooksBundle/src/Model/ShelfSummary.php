<?php

namespace App\BooksBundle\Model;

use App\CoreBundle\Model\Metadata\ContentRating;
use App\CoreBundle\Model\Metadata\MetadataStatus;

/**
 * One row of the shelves index (GET /shelves): a shelf, or the books in no shelf (`id`, `name` and `path` null), with
 * what the current user has read of it and its cover: the one of the first volume of its main series, unless an admin chose
 * another.
 */
readonly class ShelfSummary
{
    public function __construct(
        public ?int                $id,
        public ?string             $name,
        public ?string             $path,
        public int                 $booksCount = 0,
        /** Books the user has finished (fraction 1) */
        public int                 $readCount = 0,
        /** Books the user has started and not finished */
        public int                 $readingCount = 0,
        /** Sub-folders holding books: below the shelf path, or below the library root for the books in no shelf */
        public int                 $foldersCount = 0,
        /** When the user last read one of its books (a progress beyond the start) */
        public ?\DateTimeInterface $lastRead = null,
        /** When its newest book was registered */
        public ?\DateTimeInterface $lastAdded = null,
        /** ShelfSeriesSorter::findCoverBook(); null when an admin chose another cover for the shelf */
        public ?int                $coverBookId = null,
        /** The thumbnail of the cover, null until the one of that book is made (CoverWarmup) */
        public ?string             $coverUrl = null,
        /** @var list<array{title: string, date: string}> of its series, after the last one it has (NewVolumeFinder) */
        public array               $newVolumes = [],
        /** @var list<array{title: string, date: string}> the ones it does not have, before the last one */
        public array               $skippedVolumes = [],
        /** @var list<string> from its metadata, like the next four: the index is filtered by them */
        public array               $authors = [],
        /** @var list<string> */
        public array               $genres = [],
        public ?MetadataStatus     $status = null,
        public ?ContentRating      $contentRating = null,
        /** In English */
        public ?bool               $licensed = null,
        /** Its folder is gone from the disk */
        public bool                $missing = false,
        /** Books whose file is gone from the disk */
        public int                 $missingCount = 0,
    ) {
    }
}
