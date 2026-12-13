<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\Api\EditorFileInput;
use App\BooksBundle\Model\Api\EditorSaveInput;
use App\BooksBundle\Service\Editor\BookEditor;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\PreconditionRequiredHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The EPUB editor of a book (BookEditor; BooksBundle README §6), for books admins only: open, the files, Save,
 * Discard, Close. Thin: every action delegates to BookEditor, and handle() turns its exceptions into HTTP answers
 * (AbstractBookEditorController); 428 a write without If-Match.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorController extends AbstractBookEditorController
{
    /**
     * Applies to every file served from the working copy, even when its URL is opened by hand: the files come from
     * an EPUB, so they run no script and embed no plugin, on the site's own origin.
     */
    public const string CONTENT_SECURITY_POLICY = "default-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'none'; object-src 'none'; form-action 'none'";

    public function __construct(private readonly BookEditor $editor)
    {
    }

    /**
     * Opens the editor: extracts the file into a working copy, or takes up the session already open. Answers the
     * state (see state()).
     */
    #[Route('', name: 'open', methods: ['POST'])]
    public function open(#[CurrentUser] ?User $user, #[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->editor->open($book, $user)));
    }

    /**
     * The state of the session: {book_id, opened, opened_by, last_saved, dirty, modified_count, source_changed,
     * opf_path, version, package_error, files: [...], without_anchor: {bookmarks, notes, positions}}.
     */
    #[Route('', name: 'state', methods: ['GET'])]
    public function state(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->editor->getState($book)));
    }

    /**
     * "Discard changes": removes the working copy and the session.
     */
    #[Route('', name: 'discard', methods: ['DELETE'])]
    public function discard(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, function () use ($book): Response {
            $this->editor->discard($book);

            return $this->json(['id' => $book->getId()]);
        });
    }

    /**
     * "Close": removes the session when it has nothing to save. Answers {closed}.
     */
    #[Route('/close', name: 'close', methods: ['POST'])]
    public function close(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json(['closed' => $this->editor->close($book)]));
    }

    /**
     * "Save": rebuilds the .epub from the working copy. Answers {state, warnings, saved} (saved: false when there was
     * nothing to write).
     */
    #[Route('/save', name: 'save', methods: ['POST'])]
    public function save(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] ?EditorSaveInput         $input = null,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->editor->save($book, $input?->overwrite ?? false)));
    }

    /**
     * A file of the working copy as it is, with its media type and ETag (the editor, the loader of the whole-book
     * preview). A normal Response, not a BinaryFileResponse: in production that one goes through X-Accel-Redirect
     * and Caddy, which may not keep the headers set here.
     */
    #[Route('/files/{path}', name: 'file_get', requirements: ['path' => '.+'], methods: ['GET'])]
    public function fileGet(Request $request, #[MapEntity(message: "Book not found.")] Book $book, string $path): Response
    {
        return $this->handle($book, fn (): Response => $this->fileResponse($request, $this->editor->readFile($book, $path)));
    }

    /**
     * The same file for the preview iframe (README §6.7): an obfuscated font comes de-obfuscated, so the page can use
     * it; everything else is the same as /files. A path prefix, not a parameter: the relative URLs of a page (its
     * style sheets, images, fonts) resolve to this same route.
     */
    #[Route('/preview/{path}', name: 'preview', requirements: ['path' => '.+'], methods: ['GET'])]
    public function preview(Request $request, #[MapEntity(message: "Book not found.")] Book $book, string $path): Response
    {
        return $this->handle($book, fn (): Response => $this->fileResponse($request, $this->editor->readFile($book, $path, deobfuscate: true)));
    }

    /**
     * Writes a text file of the working copy: {content}, with the ETag it was loaded with in If-Match. Answers
     * {etag}, the new one.
     */
    #[Route('/files/{path}', name: 'file_put', requirements: ['path' => '.+'], methods: ['PUT'])]
    public function filePut(
        Request                                       $request,
        #[MapEntity(message: "Book not found.")] Book $book,
        string                                        $path,
        #[MapRequestPayload] EditorFileInput          $input,
    ): Response {
        $ifMatch = self::parseEtag($request->headers->get('If-Match'));
        if ($ifMatch === null) {
            throw new PreconditionRequiredHttpException('The If-Match header (the ETag the file was loaded with) is required.');
        }

        return $this->handle($book, function () use ($book, $path, $input, $ifMatch): Response {
            $etag = $this->editor->writeFile($book, $path, (string) $input->content, $ifMatch);

            return $this->json(['etag' => $etag], headers: ['ETag' => '"' . $etag . '"']);
        });
    }

    /**
     * @param array{path: string, content: string, media_type: string, etag: string} $file
     */
    private function fileResponse(Request $request, array $file): Response
    {
        $response = new Response($file['content'], Response::HTTP_OK, [
            'Content-Type' => $file['media_type'],
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        // Always asked again (an edited CSS must show at the next reload), answered 304 while unchanged. The browser
        // sends back the ETag as the proxy changed it ("…-zstd"): compared on the sha1 alone
        $response->setEtag($file['etag']);
        $response->headers->set('Cache-Control', 'no-cache, private');
        if (self::parseEtag($request->headers->get('If-None-Match')) === $file['etag']) {
            $response->setNotModified();
        }

        return $response;
    }

}
