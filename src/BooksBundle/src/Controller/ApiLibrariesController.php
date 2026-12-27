<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\LibrarySummary;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\LibraryManager;
use App\CoreBundle\Exception\InvalidLibraryFolderException;
use App\CoreBundle\Exception\LibraryConflictException;
use App\CoreBundle\Model\Library\LibraryEditInput;
use App\CoreBundle\Model\Library\LibraryFoldersQuery;
use App\CoreBundle\Model\Library\LibraryInput;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The libraries themselves; everything inside one is under /api/libraries/{library}. The readers get the list and the
 * library of a book or a shelf, the books admins add, rename and delete libraries (LibraryManager).
 */
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
#[Route('/api', name: 'api_', format: 'json')]
class ApiLibrariesController extends AbstractController
{
    use BookProblemTrait;

    /**
     * Every library by name, with its counts; its folder on the server only for the books admins.
     */
    #[Route('/libraries', name: 'libraries', methods: ['GET'])]
    public function apiLibraries(LibraryRepository $libraries): Response
    {
        return $this->json($libraries->findSummaries(), context: [
            'groups' => $this->isGranted('ROLE_ADMIN_BOOKS')
                ? [LibrarySummary::GROUP, LibrarySummary::ADMIN_GROUP]
                : [LibrarySummary::GROUP],
        ]);
    }

    /**
     * What the "Manage libraries" drawer needs (LibraryOverview): the libraries, the ones whose folder is not there,
     * and the folders that can be added.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/libraries/manage', name: 'libraries_manage', methods: ['GET'])]
    public function apiLibrariesManage(LibraryManager $manager): Response
    {
        return $this->json($manager->overview(), context: ['groups' => [LibrarySummary::GROUP, LibrarySummary::ADMIN_GROUP]]);
    }

    /**
     * The folders right inside {folder}, to choose the one of a new library level by level: {folders: [{path,
     * contains_library}]}. 400 for a folder that is not below the allowed ones, as when it is added.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/libraries/folders', name: 'libraries_folders', methods: ['GET'])]
    public function apiLibrariesFolders(#[MapQueryString] LibraryFoldersQuery $query, LibraryManager $manager): Response
    {
        return $this->handle(fn (): Response => $this->json(
            ['folders' => $manager->foldersIn($query->folder)],
            context: ['groups' => [LibrarySummary::ADMIN_GROUP]],
        ));
    }

    /**
     * Adds a library on a folder of the server: 400 for a folder that cannot be one, 409 when the name or the folder
     * is taken.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/libraries', name: 'libraries_add', methods: ['POST'])]
    public function apiLibrariesAdd(#[MapRequestPayload] LibraryInput $input, LibraryManager $manager): Response
    {
        return $this->handle(fn (): Response => $this->json(['id' => $manager->create($input->name, $input->folder)->getId()]));
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/libraries/{library}', name: 'libraries_id_edit', requirements: ['library' => '\d+'], methods: ['PUT'])]
    public function apiLibrariesEdit(
        #[MapEntity(message: "Library not found.")] Library $library,
        #[MapRequestPayload] LibraryEditInput               $input,
        LibraryManager                                      $manager,
    ): Response
    {
        return $this->handle(function () use ($library, $input, $manager): Response {
            $manager->rename($library, $input->name);

            return $this->json(['id' => $library->getId()]);
        });
    }

    /**
     * Deletes a library without books and shelves (409 otherwise); its folder stays as it is.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/libraries/{library}', name: 'libraries_id_delete', requirements: ['library' => '\d+'], methods: ['DELETE'])]
    public function apiLibrariesDelete(
        #[MapEntity(message: "Library not found.")] Library $library,
        LibraryManager                                      $manager,
    ): Response
    {
        return $this->handle(function () use ($library, $manager): Response {
            // The entity has no id left once it is deleted
            $id = $library->getId();
            $manager->delete($library);

            return $this->json(['id' => $id]);
        });
    }

    /**
     * The library of a book, for the addresses without one ("/books/12", from before there were several libraries).
     */
    #[Route('/books/{book}/library', name: 'books_id_library', requirements: ['book' => '\d+'], methods: ['GET'])]
    public function apiBooksIdLibrary(#[MapEntity(message: "Book not found.")] Book $book): Response
    {
        return $this->libraryOf($book);
    }

    /**
     * The library of a shelf, for "/library/shelves/12" in the same way.
     */
    #[Route('/shelves/{shelf}/library', name: 'shelves_id_library', requirements: ['shelf' => '\d+'], methods: ['GET'])]
    public function apiShelvesIdLibrary(#[MapEntity(message: "Shelf not found.")] Shelf $shelf): Response
    {
        return $this->libraryOf($shelf);
    }

    private function libraryOf(Book|Shelf $item): Response
    {
        return $item->getLibraryId() === null
            ? $this->problem(Response::HTTP_NOT_FOUND, 'It is in no library.')
            : $this->json(['library_id' => $item->getLibraryId()]);
    }

    /**
     * Runs an action and turns the refusals of LibraryManager into answers with their message, in the shape of
     * BookProblemTrait: UserFacingHttpExceptionSubscriber would give them another title.
     *
     * @param callable(): Response $action
     */
    private function handle(callable $action): Response
    {
        try {
            return $action();
        } catch (InvalidLibraryFolderException|LibraryConflictException $e) {
            return $this->problem($e->getStatusCode(), $e->getMessage());
        }
    }
}
