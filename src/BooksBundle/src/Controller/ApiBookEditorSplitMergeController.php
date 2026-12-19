<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Model\Api\EditorMergeInput;
use App\BooksBundle\Model\Api\EditorMergePreviewInput;
use App\BooksBundle\Model\Api\EditorSplitInput;
use App\BooksBundle\Model\Api\EditorSplitPreviewInput;
use App\BooksBundle\Service\Editor\BookSplitMerge;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Split a page at the cursor and merge pages in the EPUB editor (BookSplitMerge; BooksBundle README §6.18), for books
 * admins only, each with a preview that writes nothing first. The changes answer as BookEditor::change(): {result,
 * changed, added, renamed, deleted, state}. A page, or a file whose references change, that is not well-formed is a
 * 422 with not_well_formed: [{path, line, message}], as for a rename.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_split_merge_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorSplitMergeController extends AbstractBookEditorController
{
    public function __construct(private readonly BookSplitMerge $splitMerge)
    {
    }

    /**
     * What splitting {path} at {line, column} would do, nothing written: {path, etag, new_path, line, column, reopened,
     * moved_ids, files: [{path, references}], not_well_formed, skipped}.
     */
    #[Route('/split/preview', name: 'split_preview', methods: ['POST'])]
    public function splitPreview(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorSplitPreviewInput  $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->notWellFormedAs422(fn (): Response => $this->json(
            $this->splitMerge->splitPreview($book, $input->path, $input->line, $input->column),
        )));
    }

    /**
     * Splits {path} at {line, column}, when its sha1 is still {etag} (409 etag_mismatch otherwise). Answers {result:
     * {path, new_path, files}, changed, added, ...}: the page in changed, the new page in added.
     */
    #[Route('/split', name: 'split', methods: ['POST'])]
    public function split(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorSplitInput         $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->notWellFormedAs422(fn (): Response => $this->json(
            $this->splitMerge->split($book, $input->path, $input->etag, $input->line, $input->column),
        )));
    }

    /**
     * What merging {paths} would do, nothing written: {path, pages: [{path, etag, part_id, id_added}], warnings,
     * duplicate_ids: [{id, path, line}], files: [{path, references}], not_well_formed, skipped}.
     */
    #[Route('/merge/preview', name: 'merge_preview', methods: ['POST'])]
    public function mergePreview(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorMergePreviewInput  $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->notWellFormedAs422(fn (): Response => $this->json(
            $this->splitMerge->mergePreview($book, $input->paths),
        )));
    }

    /**
     * Merges {files: [{path, etag}]} into the first of them in spine order, when each one is still as previewed (409
     * etag_mismatch otherwise). Answers {result: {path, merged, files, warnings}, changed, deleted, ...}: the first page
     * in changed, the others in deleted.
     */
    #[Route('/merge', name: 'merge', methods: ['POST'])]
    public function merge(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorMergeInput         $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->notWellFormedAs422(fn (): Response => $this->json(
            $this->splitMerge->merge($book, $input->files),
        )));
    }

    /**
     * Files not well-formed refuse a split or a merge: a 422 that lists them, for the dialog to link each one.
     *
     * @param callable(): Response $action
     */
    private function notWellFormedAs422(callable $action): Response
    {
        try {
            return $action();
        } catch (EditorFilesNotWellFormedException $e) {
            return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage(), ['not_well_formed' => $e->getFiles()]);
        }
    }
}
