<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Service\Editor\EpubCheck\BookEpubChecker;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * EPUBCheck on the working copy of a book (BookEpubChecker; BooksBundle README §6.13), a tool of the EPUB editor:
 * start a run, read its status and problems. The run itself is made by a worker of the "books_editor" queue; the
 * page asks the status every few seconds while it is queued or running.
 *
 * Both answer the run: {available, status (none, queued, running, done, failed), queued_at, started_at, finished_at,
 * stale, error, version, counts: {error, warning, info}, problems: [{path, line, column, severity, message, source}],
 * changed}. 404 when the book is not open in the editor, 422 (start) when EPUBCheck is not installed.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_epubcheck_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorEpubCheckController extends AbstractBookEditorController
{
    public function __construct(private readonly BookEpubChecker $checker)
    {
    }

    /**
     * Queues a run on the working copy as it is now (the page writes its pending tabs first), or answers the run
     * already queued or running. 202: the run is made by a worker.
     */
    #[Route('/epubcheck', name: 'start', methods: ['POST'])]
    public function start(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        // EPUBCheck not installed (EpubCheckUnavailableException, an EditorException): a 422 with the reason, by handle()
        return $this->handle($book, fn (): Response => $this->json($this->checker->start($book), Response::HTTP_ACCEPTED));
    }

    /**
     * The run of the working copy, status "none" before the first one.
     */
    #[Route('/epubcheck', name: 'status', methods: ['GET'])]
    public function status(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->checker->status($book)));
    }
}
