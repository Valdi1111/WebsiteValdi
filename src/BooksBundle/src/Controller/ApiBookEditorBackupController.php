<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\Api\EditorRestoreInput;
use App\BooksBundle\Service\Editor\BookBackup;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The .bak of a book open in the editor (BookBackup; BooksBundle README §6.17), for books admins only: the comparison
 * with the working copy, one file of the .bak as it is, and the restore of files or of the whole book (an answer of
 * BookEditor::change(): {result, changed, added, renamed, deleted, state}).
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_backup_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorBackupController extends AbstractBookEditorController
{
    public function __construct(private readonly BookBackup $backup)
    {
    }

    /**
     * The .bak against the working copy: {exists, name, size, modified, files: [{path, backup_path, status, size,
     * backup_size, text}], identical}; exists false when the book has none yet.
     */
    #[Route('/backup', name: 'compare', methods: ['GET'])]
    public function compare(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->backup->compare($book)));
    }

    /**
     * A file of the .bak as it is, with the headers of the working copy's files (ApiBookEditorController::fileGet()):
     * its media type, the CSP, nosniff, no-cache and its sha1 as ETag (304 while unchanged). 404 when the .bak has
     * no such file.
     */
    #[Route('/backup/files/{path}', name: 'file_get', requirements: ['path' => '.+'], methods: ['GET'])]
    public function fileGet(Request $request, #[MapEntity(message: "Book not found.")] Book $book, string $path): Response
    {
        return $this->handle($book, function () use ($request, $book, $path): Response {
            $file = $this->backup->readFile($book, $path);
            $response = new Response($file['content'], Response::HTTP_OK, [
                'Content-Type' => $file['media_type'],
                'Content-Security-Policy' => ApiBookEditorController::CONTENT_SECURITY_POLICY,
                'X-Content-Type-Options' => 'nosniff',
            ]);
            $response->setEtag($file['etag']);
            $response->headers->set('Cache-Control', 'no-cache, private');
            if (self::parseEtag($request->headers->get('If-None-Match')) === $file['etag']) {
                $response->setNotModified();
            }

            return $response;
        });
    }

    /**
     * Restores {paths} of the .bak, or {all: true} the whole book, into the working copy. Answers {result: {restored,
     * added, deleted}, changed, added, renamed, deleted, state}.
     */
    #[Route('/backup/restore', name: 'restore', methods: ['POST'])]
    public function restore(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorRestoreInput       $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->backup->restore($book, $input->paths, $input->all)));
    }
}
