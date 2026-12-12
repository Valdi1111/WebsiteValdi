<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Model\Api\ShelfEditInput;
use App\BooksBundle\Model\Api\ShelfInput;
use App\BooksBundle\Model\Channel;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\BookFileLocator;
use App\BooksBundle\Service\BookFolderGrouper;
use App\BooksBundle\Service\ShelfSummaryBuilder;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiShelvesController extends AbstractController
{

    private Library $library;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BookFileLocator        $locator,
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
     * A shelf of another library is "not found", as if the id did not exist
     */
    private function assertShelfInLibrary(Shelf $shelf): void
    {
        if ($shelf->getLibraryId() !== $this->getLibrary()->getId()) {
            throw new NotFoundHttpException('Shelf not found.');
        }
    }

    /**
     * The shelves index: every shelf of the library by name, and the books in no shelf, each with its counts, the
     * progress of the user and a cover (ShelfSummary). The page also listens to "All books" to refresh the counts.
     */
    #[Route('/shelves', name: 'shelves', methods: ['GET'])]
    public function apiShelves(
        Request $req,
        #[CurrentUser] ?User $user,
        BookRepository $bookRepo,
        ShelfSummaryBuilder $summaryBuilder,
        Authorization $authorization,
    ): Response
    {
        $authorization->setCookie($req, [Channel::LIBRARY_SHELVES, Channel::LIBRARY_ALL]);
        return $this->json($summaryBuilder->build(
            $this->getLibrary()->getShelves(),
            $bookRepo->shelfStatistics($this->getLibrary(), $user),
        ));
    }

    /**
     * Creates a shelf on a first-level folder of the library and attaches every book below that folder. 400 for a
     * path that could leave the library or a deeper folder, 404 for a folder that does not exist, 409 when the name
     * or the folder already has a shelf (both are unique across the libraries).
     *
     * Only first-level folders: "Add books" and "find new" give a new book the shelf of its first-level folder, so a
     * shelf on "/A/B" would never get the books added later, and would take its books away from the shelf of "/A".
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves', name: 'shelves_add', methods: ['POST'])]
    public function apiShelvesAdd(
        #[MapRequestPayload] ShelfInput $input,
        BookRepository $bookRepo,
        ShelfRepository $shelfRepo,
    ): Response
    {
        try {
            $path = $this->locator->normalize($input->path);
        } catch (InvalidBookPathException $e) {
            throw new BadRequestHttpException('Invalid shelf path.', $e);
        }
        if (substr_count($path, '/') !== 1) {
            throw new BadRequestHttpException('A shelf must be a folder at the root of the library.');
        }
        if (!$this->getLibrary()->getFilesystem()->directoryExists($path)) {
            throw new NotFoundHttpException('This folder does not exist in the library.');
        }
        $name = trim($input->name);
        if ($shelfRepo->findOneBy(['path' => $path]) !== null) {
            throw new ConflictHttpException('This folder already has a shelf.');
        }
        $this->assertNameIsFree($shelfRepo, $name);

        $shelf = new Shelf()
            ->setPath($path)
            ->setName($name)
            ->setLibrary($this->getLibrary());
        foreach ($bookRepo->getWithPath($this->getLibrary(), $shelf->getPath()) as $book) {
            $shelf->addBook($book);
        }
        $this->entityManager->persist($shelf);
        $this->entityManager->flush();
        return $this->json($shelf);
    }

    private function assertNameIsFree(ShelfRepository $shelfRepo, string $name, ?Shelf $except = null): void
    {
        $existing = $shelfRepo->findOneBy(['name' => $name]);
        if ($existing !== null && $existing !== $except) {
            throw new ConflictHttpException('Another shelf already has this name.');
        }
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}', name: 'shelves_id_edit', requirements: ['shelf' => '\d+'], methods: ['PUT'])]
    public function apiShelvesEdit(
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        #[MapRequestPayload] ShelfEditInput $input,
        ShelfRepository $shelfRepo,
    ): Response
    {
        $this->assertShelfInLibrary($shelf);
        $name = trim($input->name);
        $this->assertNameIsFree($shelfRepo, $name, $shelf);
        $shelf->setName($name);
        $this->entityManager->flush();
        return $this->json($shelf);
    }

    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}', name: 'shelves_id_delete', requirements: ['shelf' => '\d+'], methods: ['DELETE'])]
    public function apiShelvesDelete(#[MapEntity(message: "Shelf not found.")] Shelf $shelf): Response
    {
        $this->assertShelfInLibrary($shelf);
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
        Authorization $authorization,
    ): Response
    {
        $this->assertShelfInLibrary($shelf);
        $authorization->setCookie($req, [sprintf(Channel::LIBRARY_SHELVES_ID, $shelf->getId())]);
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
