<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Model\Api\EditorAddFilesInput;
use App\BooksBundle\Model\Api\EditorCoverInput;
use App\BooksBundle\Model\Api\EditorNewXhtmlInput;
use App\BooksBundle\Model\Api\EditorPathsInput;
use App\BooksBundle\Model\Api\EditorRenameInput;
use App\BooksBundle\Model\Api\EditorSpineInput;
use App\BooksBundle\Service\Editor\BookFileOperations;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The file operations of the EPUB editor (BookFileOperations; BooksBundle README §6.10), for books admins only: add
 * or import files, a new XHTML file, delete, rename and move (each with a dry run first), the spine, the cover.
 * The changes answer as BookEditor::change(): {result, changed, added, renamed, deleted, state}.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_files_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorFilesController extends AbstractBookEditorController
{
    public function __construct(private readonly BookFileOperations $operations)
    {
    }

    /**
     * Adds the files of a multipart upload ("files[]"), each at its path ("paths[]", in the same order); the new
     * pages go into the spine after "after", else at the end. Answers {result: {added}, ...}.
     */
    #[Route('/add', name: 'add', methods: ['POST'])]
    public function add(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorAddFilesInput      $input,
        #[MapUploadedFile] UploadedFile               ...$files,
    ): Response {
        return $this->handle($book, function () use ($book, $input, $files): Response {
            $files = array_values($files);
            // PHP drops the files beyond max_file_uploads (or beyond post_max_size) without a word: the paths tell
            if (count($files) !== count($input->paths)) {
                throw new EditorException(sprintf('%d file(s) were sent, %d arrived: send at most %d files at once, of at most %d MB.', count($input->paths), count($files), BookFileOperations::MAX_UPLOAD_FILES, BookFileOperations::MAX_FILE_BYTES / 1024 / 1024));
            }
            $added = [];
            foreach ($files as $index => $file) {
                if (!$file->isValid()) {
                    throw new EditorException(sprintf('"%s" did not arrive: %s', $file->getClientOriginalName(), $file->getErrorMessage()));
                }
                if ($file->getSize() > BookFileOperations::MAX_FILE_BYTES) {
                    throw new EditorException(sprintf('"%s" is too large (%d MB at most).', $file->getClientOriginalName(), BookFileOperations::MAX_FILE_BYTES / 1024 / 1024));
                }
                $added[] = ['name' => $input->paths[$index], 'content' => $file->getContent()];
            }

            return $this->json($this->operations->add($book, $added, $input->after));
        });
    }

    /**
     * A new XHTML page at {path}, after the page {after} in the spine (else at the end). Answers {result: {added}, ...}.
     */
    #[Route('/add/xhtml', name: 'add_xhtml', methods: ['POST'])]
    public function addXhtml(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorNewXhtmlInput      $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->operations->newXhtml($book, $input->path, $input->after)));
    }

    /**
     * What deleting {paths} would leave, nothing changed: {files, references: [{path, line, href, target}], skipped}.
     */
    #[Route('/delete/preview', name: 'delete_preview', methods: ['POST'])]
    public function deletePreview(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorPathsInput         $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->operations->deletePreview($book, $input->paths)));
    }

    /**
     * Deletes {paths}. Answers {result: {deleted, warnings}, ...}.
     */
    #[Route('/delete', name: 'delete', methods: ['POST'])]
    public function delete(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorPathsInput         $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->operations->delete($book, $input->paths)));
    }

    /**
     * What renaming {renames: [{from, to}]} would change, nothing written: {renames, files: [{path, references}],
     * not_well_formed: [{path, line, message}], skipped}.
     */
    #[Route('/rename/preview', name: 'rename_preview', methods: ['POST'])]
    public function renamePreview(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorRenameInput        $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->operations->renamePreview($book, $input->renames)));
    }

    /**
     * Renames {renames: [{from, to}]} and changes the references. Answers {result: {renamed, files}, ...}; 422 with
     * not_well_formed when files to change are not well-formed.
     */
    #[Route('/rename', name: 'rename', methods: ['POST'])]
    public function rename(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorRenameInput        $input,
    ): Response {
        return $this->handle($book, function () use ($book, $input): Response {
            try {
                return $this->json($this->operations->rename($book, $input->renames));
            } catch (EditorFilesNotWellFormedException $e) {
                return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage(), ['not_well_formed' => $e->getFiles()]);
            }
        });
    }

    /**
     * The spine {spine: [{path, linear}]} in its new order. Answers {result: {spine}, ...}.
     */
    #[Route('/spine', name: 'spine', methods: ['PUT'])]
    public function spine(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorSpineInput         $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->operations->setSpine($book, $input->spine)));
    }

    /**
     * The image {path} becomes the cover. Answers {result: {cover}, ...}.
     */
    #[Route('/cover', name: 'cover', methods: ['PUT'])]
    public function cover(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorCoverInput         $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->operations->setCover($book, $input->path)));
    }
}
