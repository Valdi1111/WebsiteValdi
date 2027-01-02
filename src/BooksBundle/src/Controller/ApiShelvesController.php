<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Entity\ShelfPart;
use App\BooksBundle\Exception\InvalidBookPathException;
use App\BooksBundle\Exception\LibraryUnavailableException;
use App\BooksBundle\Exception\ShelfConflictException;
use App\BooksBundle\Exception\ShelfFolderNotFoundException;
use App\BooksBundle\Model\Api\ShelfEditInput;
use App\BooksBundle\Model\Api\ShelfFolderInput;
use App\BooksBundle\Model\Api\ShelfInput;
use App\BooksBundle\Model\Api\ShelfPreviewQuery;
use App\BooksBundle\Model\Api\ShelfSourcesInput;
use App\BooksBundle\Model\Channel;
use App\BooksBundle\Normalizer\BookMetadataNormalizer;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Repository\ShelfRepository;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\Release\ReleaseCheckProgress;
use App\BooksBundle\Service\Release\ShelfReleaseUpdater;
use App\BooksBundle\Service\ShelfCreator;
use App\BooksBundle\Service\ShelfRemover;
use App\BooksBundle\Service\ShelfSummaryBuilder;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Metadata\SeriesMetadataEditor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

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
     * Runs an action and turns the refusals of ShelfCreator, and a RanobeDB that does not answer, into answers with their
     * message (BookProblemTrait).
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
        } catch (HttpClientException) {
            return $this->problem(Response::HTTP_BAD_GATEWAY, 'RanobeDB does not answer: try again later.');
        }
    }

    private function unknownSeries(): Response
    {
        return $this->problem(Response::HTTP_UNPROCESSABLE_ENTITY, 'RanobeDB has no series with this id.');
    }

    private static function writeSources(Shelf|ShelfPart $owner, ShelfSourcesInput $input): void
    {
        $owner->setOriginalUrl(SeriesMetadataEditor::text($input->originalUrl))
            ->setTranslationGroup(SeriesMetadataEditor::text($input->translationGroup));
    }

    /**
     * The shelves index: every shelf of the library by name, and the books in no shelf, each with its counts, the
     * progress of the user and a cover (ShelfSummary), and `upcoming_volumes`, the ones of every shelf by date.
     */
    #[Route('/shelves', name: 'shelves', methods: ['GET'])]
    public function apiShelves(
        #[CurrentUser] ?User $user,
        BookRepository $bookRepo,
        ShelfRepository $shelfRepository,
        ShelfMetadataRepository $metadataRepository,
        ShelfSummaryBuilder $summaryBuilder,
    ): Response
    {
        $shelves = $shelfRepository->findWithSeries($this->getLibrary());

        return $this->json($summaryBuilder->build(
            $shelves,
            $bookRepo->shelfStatistics($this->getLibrary(), $user),
            $metadataRepository->findByShelves(array_map(static fn (Shelf $shelf): int => (int) $shelf->getId(), $shelves)),
        ));
    }

    /**
     * Queues a check for new volumes of every shelf of the library (books:releases:check, on the operations_async worker) and
     * answers its state: the one already waiting or running, if any.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/check-releases', name: 'shelves_check_releases', methods: ['POST'])]
    public function apiShelvesCheckReleases(ReleaseCheckProgress $checkProgress, MessageBusInterface $bus): Response
    {
        $progress = $checkProgress->of($this->getLibrary());
        if (!$progress->isActive()) {
            $progress->queue();
            // Not tried again by the queue: a failed check is in the panel, and the button starts a new one
            $bus->dispatch(new RunCommandMessage("books:releases:check --library={$this->getLibrary()->getId()}", throwOnFailure: false), [new TransportNamesStamp('operations_async')]);
        }

        return $this->json($progress->get(), Response::HTTP_ACCEPTED);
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
     * library is not there. The worker then looks for its series (ShelfMetadataRefresher).
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves', name: 'shelves_add', methods: ['POST'])]
    public function apiShelvesAdd(#[MapRequestPayload] ShelfInput $input, ShelfMetadataRefresher $refresher): Response
    {
        return $this->handle(function () use ($input, $refresher): Response {
            $shelf = $this->shelfCreator->create($this->getLibrary(), $input->path, $input->name);
            $refresher->start($this->getLibrary(), $shelf->getId());

            return $this->json($shelf);
        }, needsFolder: true);
    }

    /**
     * Changes the name of a shelf, which is then locked: no refresh of the metadata changes it. Also its series on
     * RanobeDB, which is read at once, and where its files come from. Answers the shelf (ShelfView). 409 for the
     * name of another shelf, 422 for a series that does not exist, 502 when RanobeDB does not answer; nothing is saved
     * then. A series that the admin chooses gives its title at once. The worker then reads the other series of the shelf, and
     * looks again for a match that no admin chose.
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}', name: 'shelves_id_edit', requirements: ['shelf' => '\d+'], methods: ['PUT'])]
    public function apiShelvesEdit(
        #[CurrentUser] User $user,
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        #[MapRequestPayload] ShelfEditInput $input,
        ShelfReleaseUpdater $releaseUpdater,
        ShelfMetadataRepository $metadataRepository,
        ShelfMetadataUpdater $metadataUpdater,
        ShelfMetadataRefresher $refresher,
        ShelfView $view,
    ): Response
    {
        return $this->handle(function () use ($user, $shelf, $input, $releaseUpdater, $metadataRepository, $metadataUpdater, $refresher, $view): Response {
            $name = trim($input->name);
            $this->shelfCreator->assertNameIsFree($this->getLibrary(), $name, $shelf);
            if ($name !== $shelf->getName()) {
                $shelf->setName($name);
                $metadataRepository->findOrNew($shelf)->lock('title');
            }
            self::writeSources($shelf, $input);
            $isSeriesChanged = $input->ranobedbId !== $shelf->getRanobedbId();
            $isSeriesChosen = $input->ranobedbId !== null && ($isSeriesChanged || ($input->ranobedbManual && !$shelf->isRanobedbManual()));
            if ($isSeriesChanged) {
                // First: without a number the series is found by the name, which may be the title of the old one
                $metadataUpdater->forgetSeries($shelf);
                $shelf->setRanobedbId($input->ranobedbId);
            }
            if ($isSeriesChanged || $isSeriesChosen) {
                $shelf->setRanobedbManual($isSeriesChosen);
                $found = $releaseUpdater->update($shelf);
                if ($found === null && $input->ranobedbId !== null) {
                    return $this->unknownSeries();
                }
                if ($isSeriesChosen && $found->title !== null) {
                    $metadataUpdater->rename($shelf, $found->title);
                }
            }
            $this->entityManager->flush();
            if ($isSeriesChanged || $isSeriesChosen) {
                $refresher->startAgain($shelf);
            }
            return $this->json($view->detail($user, $shelf));
        });
    }

    /**
     * Changes a sub-folder of a shelf, as the action above: its series on RanobeDB, which is read at once, and where its files
     * come from. Without a number the titles of its books say the series. Answers the section (ShelfView::section()).
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}/part', name: 'shelves_id_part_edit', requirements: ['shelf' => '\d+'], methods: ['PUT'])]
    public function apiShelvesPartEdit(
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        #[MapRequestPayload] ShelfFolderInput $part,
        #[MapRequestPayload] ShelfSourcesInput $input,
        ShelfReleaseUpdater $releaseUpdater,
        ShelfView $view,
    ): Response
    {
        return $this->handle(function () use ($shelf, $part, $input, $releaseUpdater, $view): Response {
            // A 404 for a folder without books, before anything changes
            $view->section($shelf, $part->folder);
            if ($input->ranobedbId !== $shelf->findPart($part->folder)?->getRanobedbId() && !$releaseUpdater->choose($shelf, $part->folder, $input->ranobedbId)) {
                return $this->unknownSeries();
            }
            self::writeSources($shelf->findOrNewPart($part->folder), $input);
            $this->entityManager->flush();

            return $this->json($view->section($shelf, $part->folder));
        });
    }

    /**
     * Its books stay, in no shelf. The ones of a shelf whose folder is gone go with it (ShelfRemover).
     */
    #[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
    #[Route('/shelves/{shelf}', name: 'shelves_id_delete', requirements: ['shelf' => '\d+'], methods: ['DELETE'])]
    public function apiShelvesDelete(#[MapEntity(message: "Shelf not found.")] Shelf $shelf, ShelfRemover $remover): Response
    {
        try {
            $remover->remove($shelf);
        } catch (LibraryUnavailableException $e) {
            return $this->fileProblem($e);
        }

        return $this->json([]);
    }

    /**
     * The shelf with its series, its cover and the progress of the user (ShelfView).
     */
    #[Route('/shelves/{shelf}', name: 'shelves_id', requirements: ['shelf' => '\d+'], methods: ['GET'])]
    public function apiShelvesId(
        #[CurrentUser] User $user,
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        ShelfView $view,
    ): Response
    {
        return $this->json($view->detail($user, $shelf));
    }

    /**
     * The books of a shelf by path. With `withSubShelves` (the default) they are grouped by the first folder below
     * the shelf path, the books right in the shelf folder first: {shelf, groups, books_count}, where the shelf is as
     * GET /shelves/{shelf} answers it, and each sub-folder has what is known of it (ShelfView::sections()). Without it, a
     * plain list of books.
     */
    #[Route('/shelves/{shelf}/books', name: 'shelves_id_books', requirements: ['shelf' => '\d+'], methods: ['GET'])]
    public function apiShelvesIdBooks(
        Request $req,
        #[CurrentUser] User $user,
        #[MapEntity(message: "Shelf not found.")] Shelf $shelf,
        BookRepository $bookRepo,
        ShelfView $view,
    ): Response
    {
        $books = $bookRepo->findByShelf($shelf);
        $data = $books;
        if ($req->query->getBoolean('withSubShelves', true)) {
            $data = [
                'shelf' => $view->detail($user, $shelf, $books),
                'groups' => $view->sections($shelf, $books),
                'books_count' => count($books),
            ];
        }
        return $this->json($data, context: [
            BookMetadataNormalizer::FILTER_TYPE => BookMetadataNormalizer::FILTER_THUMB,
            'groups' => ['book:list']
        ]);
    }

}
