<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\ShelfConflictException;
use App\BooksBundle\Exception\ShelfFolderNotFoundException;
use App\BooksBundle\Model\Api\ShelfEditInput;
use App\BooksBundle\Model\Api\ShelfInput;
use App\BooksBundle\Model\Api\ShelfPreviewQuery;
use App\BooksBundle\Model\Channel;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\ShelfCreator;
use App\BooksBundle\Service\ShelfSummaryBuilder;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiShelvesController extends AbstractController
{
    use BookProblemTrait;

    private Library $library;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ShelfCreator           $shelfCreator,
    )
    {
    }

    protected function getLibrary(): Library
    {
        return $this->library;
    }

    public function setLibrary(#[MapEntity(id: 'library', message: "Library not found.")] Library $library): void
    {
        $this->library = $library;
    }

    /**
     * Runs an action and turns the refusals of ShelfCreator into answers with their message (BookProblemTrait).
     *
     * @param callable(): Response $action
     */
    private function handle(callable $action, bool $needsFolder = false): Response
    {
        if ($needsFolder && !$this->getLibrary()->isAvailable()) {
            return $this->problem(Response::HTTP_SERVICE_UNAVAILABLE, 'The folder of the library cannot be reached: its disk may not be mounted.');
        }
        try {
            return $action();
        } catch (InvalidBookPathException $e) {
            return $this->problem(Response::HTTP_BAD_REQUEST, $e->getMessage());
        } catch (ShelfFolderNotFoundException $e) {
            return $this->problem(Response::HTTP_NOT_FOUND, $e->getMessage());
        } catch (ShelfConflictException $e) {
            return $this->problem(Response::HTTP_CONFLICT, $e->getMessage());
        }
    }

    /**
     * The shelves index: every shelf of the library by name, and the books in no shelf, each with its counts, the
     * progress of the user and a cover (ShelfSummary). The page also listens to "All books" to refresh the counts.
     */
    #[Route('/shelves', name: 'shelves', methods: ['GET'])]
    public function apiShelves(
        #[CurrentUser] ?User $user,
        BookRepository $bookRepo,
        ShelfSummaryBuilder $summaryBuilder,
    ): Response
    {
        return $this->json($summaryBuilder->build(
            $this->getLibrary()->getShelves(),
            $bookRepo->shelfStatistics($this->getLibrary(), $user),
        ));
    }

    /**
     * What creating a shelf on a folder would do (ShelfPreview): the books that would join it and the shelves they
     * would leave, the suggested name, the files not registered yet. The same errors as the creation.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/preview', name: 'shelves_preview', methods: ['GET'])]
    public function apiShelvesPreview(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY, mapWhenEmpty: true)] ShelfPreviewQuery $query,
    ): Response
    {
        return $this->handle(fn (): Response => $this->json($this->shelfCreator->preview($this->getLibrary(), $query->path)), needsFolder: true);
    }

    /**
     * Creates a shelf on a first-level folder of the library and attaches every book below that folder
     * (ShelfCreator::create()). 400 for a path that could leave the library or a deeper folder, 404 for a folder that
     * does not exist, 409 when the name or the folder already has a shelf in this library, 503 when the folder of the
     * library is not there.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves', name: 'shelves_add', methods: ['POST'])]
    public function apiShelvesAdd(#[MapRequestPayload] ShelfInput $input): Response
    {
        return $this->handle(fn (): Response => $this->json($this->shelfCreator->create($this->getLibrary(), $input->path, $input->name)), needsFolder: true);
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}', name: 'shelves_id_edit', requirements: ['shelf' => '\d+'], methods: ['PUT'])]
    public function apiShelvesEdit(
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        #[MapRequestPayload] ShelfEditInput $input,
    ): Response
    {
        return $this->handle(function () use ($shelf, $input): Response {
            $name = trim($input->name);
            $this->shelfCreator->assertNameIsFree($this->getLibrary(), $name, $shelf);
            $shelf->setName($name);
            $this->entityManager->flush();
            return $this->json($shelf);
        });
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}', name: 'shelves_id_delete', requirements: ['shelf' => '\d+'], methods: ['DELETE'])]
    public function apiShelvesDelete(#[MapEntity(message: "Shelf not found.")] Shelf $shelf): Response
    {
        $this->entityManager->remove($shelf);
        $this->entityManager->flush();
        return $this->json([]);
    }

    /**
     * The books of a shelf by path. With `withSubShelves` (the default) they are grouped by the first folder below
     * the shelf path, the books right in the shelf folder first: {shelf: {id, name, path}, groups, books_count}.
     * Without it, a plain list of books.
     */
    #[Route('/shelves/{shelf}/books', name: 'shelves_id_books', requirements: ['shelf' => '\d+'], methods: ['GET'])]
    public function apiShelvesIdBooks(
        Request $req,
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        BookRepository $bookRepo,
        BookFolderGrouper $grouper,
    ): Response
    {
        $books = $bookRepo->findByShelf($shelf);
        $data = $books;
        if ($req->query->getBoolean('withSubShelves', true)) {
            $data = [
                'shelf' => ['id' => $shelf->getId(), 'name' => $shelf->getName(), 'path' => $shelf->getPath()],
                'groups' => $grouper->group($books, (string) $shelf->getPath(), $shelf->getName()),
                'books_count' => count($books),
            ];
        }
        return $this->json($data, context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

}
