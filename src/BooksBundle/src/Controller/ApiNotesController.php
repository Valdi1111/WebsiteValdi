<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\NoteListQuery;
use App\BooksBundle\Service\BookNoteList;
use App\BooksBundle\Service\BookNoteMarkdown;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The notes of the current user in every book of the library. The ones of a single book are in ApiBooksController.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/notes', name: 'api_libraries_id_notes', requirements: ['library' => '\d+'], format: 'json')]
class ApiNotesController extends AbstractController
{
    private Library $library;

    public function __construct(private readonly BookNoteList $noteList)
    {
    }

    public function setLibrary(#[MapEntity(id: 'library', message: "Library not found.")] Library $library): void
    {
        $this->library = $library;
    }

    /**
     * One page of the notes, grouped by book (BookNoteList::page()).
     */
    #[Route('', name: '', methods: ['GET'])]
    public function apiNotes(
        #[CurrentUser] ?User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] NoteListQuery $query,
    ): Response
    {
        return $this->json($this->noteList->page($this->library, $user, $query), context: ['groups' => ['book:note']]);
    }

    /**
     * Every note that matches the search and the colour, as a Markdown file.
     */
    #[Route('/export', name: '_export', methods: ['GET'])]
    public function apiNotesExport(
        #[CurrentUser] ?User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] NoteListQuery $query,
        BookNoteMarkdown $markdown,
    ): Response
    {
        return new Response($markdown->write($this->noteList->all($this->library, $user, $query)), headers: [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'Notes.md'),
        ]);
    }
}
