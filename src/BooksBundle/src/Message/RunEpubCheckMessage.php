<?php

namespace App\BooksBundle\Message;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Run EPUBCheck on the working copy of a book (README §6.13): queued by BookEpubChecker::start(), made by a worker of
 * the "books_editor" queue. $runId is the run the book's status file expects: a message of a run replaced since is
 * dropped.
 */
#[AsMessage('books_editor')]
final readonly class RunEpubCheckMessage
{
    public function __construct(
        public int    $bookId,
        public string $runId,
    ) {
    }
}
