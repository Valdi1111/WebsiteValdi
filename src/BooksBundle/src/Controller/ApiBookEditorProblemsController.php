<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\Api\EditorMendInput;
use App\BooksBundle\Model\Api\EditorMendPreviewInput;
use App\BooksBundle\Service\Editor\BookWellFormedness;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Well-formedness and Mend in the EPUB editor (BookWellFormedness; BooksBundle README §6.9), for books admins only:
 * the problems of the whole book, Mend's preview, and Mend written into the working copy.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_problems_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorProblemsController extends AbstractBookEditorController
{
    public function __construct(private readonly BookWellFormedness $wellFormedness)
    {
    }

    /**
     * The problems of the whole book: {problems: [{path, line, column, severity, message, source}], checked,
     * not_well_formed: [{path, etag, mendable}], skipped: [{path, reason}]}.
     */
    #[Route('/problems', name: 'list', methods: ['GET'])]
    public function problems(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->wellFormedness->problems($book)));
    }

    /**
     * Mend's preview, nothing written: {files: [{path, etag, original, mended}], skipped: [{path, reason}]}.
     */
    #[Route('/mend/preview', name: 'mend_preview', methods: ['POST'])]
    public function mendPreview(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] ?EditorMendPreviewInput  $input = null,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->wellFormedness->mendPreview($book, $input?->paths)));
    }

    /**
     * Mend written into the working copy, for the files still as the preview showed them: {result: {mended,
     * skipped}, changed: [{path, etag}], state}.
     */
    #[Route('/mend', name: 'mend', methods: ['POST'])]
    public function mend(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorMendInput          $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->wellFormedness->mend($book, $input->files)));
    }
}
