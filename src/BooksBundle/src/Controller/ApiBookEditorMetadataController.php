<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Model\Api\EditorMetadataInput;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubMetadataEditor;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The metadata editor of the EPUB editor (EpubMetadataEditor; BooksBundle README §6.12): the metadata of the package
 * document of the working copy, read and written. 409 (etag_mismatch) when the package document changed since it was
 * read, 422 when the package does not parse or a change is refused (the unique identifier, a font key, a format, an
 * NCX that cannot take a new unique identifier).
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/books/{book}/editor', name: 'api_libraries_id_books_id_editor_metadata_', requirements: ['library' => '\d+', 'book' => '\d+'], format: 'json')]
class ApiBookEditorMetadataController extends AbstractBookEditorController
{
    public function __construct(
        private readonly BookEditor         $editor,
        private readonly EpubMetadataEditor $metadata,
    ) {
    }

    /**
     * The metadata as the editor shows them (EpubMetadataEditor::read()), with the etag of the package document.
     */
    #[Route('/metadata', name: 'get', methods: ['GET'])]
    public function read(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->handle($book, fn (): Response => $this->json($this->editor->inspect(
            $book,
            fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => $this->metadata->read($copy, $package),
        )));
    }

    /**
     * Writes the metadata into the package document of the working copy. Answers {result: the metadata as read()
     * gives them, changed: [{path, etag}], state} (BookEditor::change()).
     */
    #[Route('/metadata', name: 'put', methods: ['PUT'])]
    public function write(
        #[MapEntity(message: "Book not found.")] Book $book,
        #[MapRequestPayload] EditorMetadataInput      $input,
    ): Response {
        return $this->handle($book, fn (): Response => $this->json($this->editor->change(
            $book,
            'metadata',
            fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => $this->metadata->write($copy, $package, $input),
        )));
    }
}
