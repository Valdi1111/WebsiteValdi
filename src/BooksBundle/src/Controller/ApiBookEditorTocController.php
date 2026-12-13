<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\Api\EditorTocInput;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubTocEditor;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The table of contents of the EPUB editor (EpubTocEditor; BooksBundle README §6.12): read from the nav or the NCX,
 * proposed from the headings of the pages, written into the nav and the NCX. 409 (etag_mismatch) when the nav or the
 * NCX changed since the table of contents was read, 422 when it cannot be written (an entry, a heading that changed,
 * a nav or NCX that does not parse, a book that has neither).
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_toc_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorTocController extends AbstractBookEditorController
{
    public function __construct(
        private readonly BookEditor    $editor,
        private readonly EpubTocEditor $toc,
    ) {
    }

    /**
     * The table of contents: {etag, source, nav, ncx, entries: [{title, path, fragment, depth, missing}], warnings}.
     */
    #[Route('/toc', name: 'get', methods: ['GET'])]
    public function read(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->editor->inspect(
            $book,
            fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => $this->toc->read($copy, $package),
        )));
    }

    /**
     * The headings of the pages of the spine, as a proposal (nothing is written): {headings, skipped}.
     */
    #[Route('/toc/generate', name: 'generate', methods: ['POST'])]
    public function generate(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->editor->inspect(
            $book,
            fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => $this->toc->generate($copy, $package),
        )));
    }

    /**
     * The elements of a file that have an id, to choose the target of an entry: {path, anchors, truncated}.
     */
    #[Route('/toc/anchors/{path}', name: 'anchors', requirements: ['path' => '.+'], methods: ['GET'])]
    public function anchors(#[MapEntity(message: "Book not found.")] Book $book, string $path): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->editor->inspect(
            $book,
            fn (EpubWorkingCopy $copy): array => $this->toc->anchors($copy, $path),
        )));
    }

    /**
     * Writes the table of contents into the nav and the NCX, and the ids of the headings it needs. Answers
     * {result: {toc, ids_added, warnings}, changed: [{path, etag}], state} (BookEditor::change()).
     */
    #[Route('/toc', name: 'put', methods: ['PUT'])]
    public function write(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorTocInput           $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->editor->change(
            $book,
            'toc',
            fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => $this->toc->write($copy, $package, $input),
        )));
    }
}
