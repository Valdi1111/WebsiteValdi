<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Exception\BookFileNotFoundException;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Exception\InvalidBookPathException;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Base of the controllers of the EPUB editor (BooksBundle README §6): ApiBookEditorController (open, the files,
 * Save...) and one controller per tool built on the editor (README §6.8). Attributes are not inherited, so each
 * controller repeats them, with a route name prefix of its own:
 *
 *     #[ResolveEntityFromRoute(setter: 'setLibrary')]
 *     #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
 *     #[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_<tool>_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
 *
 * Every action runs through handle(), which checks that the book is one of the library and turns the editor's
 * exceptions into HTTP answers, a JSON body {title, status, detail} whose detail is the exception's message:
 * - 400 a path that could leave the library, 404 no session / no such file / no file for the book,
 * - 409 a conflict (with its reason: etag_mismatch or source_changed), 422 a refusal (DRM, unsafe zip, not a text
 *   file, a broken package at Save, or any EditorException of a tool).
 * Answered here rather than thrown as HTTP exceptions: without debug, Symfony's error page puts the status text in
 * detail instead of the message, and the editor shows the message ("The book is protected by DRM…").
 */
abstract class AbstractBookEditorController extends AbstractController
{
    protected Library $library;

    public function setLibrary(#[MapEntity(id: 'library', message: "Library not found.")] Library $library): void
    {
        $this->library = $library;
    }

    /**
     * The ETag of an If-Match or If-None-Match header, without quotes or weak marker; null when there is none.
     *
     * Our ETags are the sha1 of the content. A compressing proxy changes them: Caddy's "encode" sends "<sha1>-zstd"
     * (or -gzip, -br) for the compressed body, and the browser sends that back. The sha1 alone is what is compared.
     */
    public static function parseEtag(?string $header): ?string
    {
        $header = trim((string) $header);
        if ($header === '' || $header === '*') {
            return null;
        }
        $etag = trim(preg_replace('/^W\//', '', $header) ?? '', '"');
        if (preg_match('/^([0-9a-f]{40})-[a-z0-9]+$/', $etag, $match)) {
            return $match[1];
        }

        return $etag === '' ? null : $etag;
    }

    /**
     * Runs an action on a book of this library, and turns the editor's exceptions into HTTP answers.
     *
     * @param callable(): Response $action
     */
    protected function handle(Book $book, callable $action): Response
    {
        if ($book->getLibraryId() !== $this->library->getId()) {
            throw new NotFoundHttpException('Book not found.');
        }
        try {
            return $action();
        } catch (EditorConflictException $e) {
            return $this->problem(Response::HTTP_CONFLICT, $e->getMessage(), ['reason' => $e->getReason()]);
        } catch (EditorNotFoundException $e) {
            return $this->problem(Response::HTTP_NOT_FOUND, $e->getMessage());
        } catch (EditorException|EpubReadException $e) {
            return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage());
        } catch (InvalidBookPathException $e) {
            return $this->problem(Response::HTTP_BAD_REQUEST, $e->getMessage());
        } catch (BookFileNotFoundException) {
            // Its message names the library's folders: the editor only needs to know the file is gone
            return $this->problem(Response::HTTP_NOT_FOUND, 'Epub file not found.');
        }
    }

    /**
     * An error answer with its message, the same shape as Symfony's problem details: {title, status, detail, ...}.
     *
     * @param array<string, mixed> $extra more fields ("reason" of a conflict)
     */
    protected function problem(int $status, string $detail, array $extra = []): JsonResponse
    {
        return new JsonResponse(['title' => Response::$statusTexts[$status] ?? 'Error', 'status' => $status, 'detail' => $detail] + $extra, $status);
    }
}
