<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\Api\EditorReplaceInput;
use App\BooksBundle\Model\Api\EditorSearchInput;
use App\BooksBundle\Service\Editor\BookFindReplace;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Find and replace of the EPUB editor (BookFindReplace; BooksBundle README §6.11), for books admins only: the dry
 * run, and the Replace that follows it. handle() (AbstractBookEditorController) turns the exceptions into answers:
 * 422 a pattern that does not compile or a file that cannot be replaced, 409 etag_mismatch a file changed since
 * the search.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_search_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorSearchController extends AbstractBookEditorController
{
    public function __construct(private readonly BookFindReplace $findReplace)
    {
    }

    /**
     * The dry run: {matches: [{path, index, line, column, before, match, after, replacement}], total, capped,
     * files: [{path, etag, count}], searched, skipped: [{path, reason, message}]}.
     */
    #[Route('/search', name: 'find', methods: ['POST'])]
    public function search(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorSearchInput        $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->findReplace->search($book, $input)));
    }

    /**
     * Replace: {search, files: [{path, etag, skip}]}. Answers {result: {replaced, files: [{path, replaced}]},
     * changed: [{path, etag}], state}.
     */
    #[Route('/replace', name: 'replace', methods: ['POST'])]
    public function replace(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorReplaceInput       $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json(
            $this->findReplace->replace($book, $input->search ?? new EditorSearchInput(), $input->files),
        ));
    }
}
