<?php

namespace App\BooksBundle\MessageHandler;

use App\BooksBundle\Message\RunEpubCheckMessage;
use App\BooksBundle\Service\Editor\EpubCheck\BookEpubChecker;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Makes an EPUBCheck run on a worker of the "books_editor" queue (README §6.13). BookEpubChecker::run() stores what
 * goes wrong with the run for the editor to show, rather than throwing: the transport does not retry it, "Run again"
 * starts a new one.
 */
#[AsMessageHandler]
final class RunEpubCheckMessageHandler
{
    public function __construct(private readonly BookEpubChecker $checker)
    {
    }

    public function __invoke(RunEpubCheckMessage $message): void
    {
        $this->checker->run($message->bookId, $message->runId);
    }
}
