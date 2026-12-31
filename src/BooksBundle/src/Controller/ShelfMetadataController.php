<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Model\Api\ShelfFolderInput;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Metadata\CoverManager;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\CoverInput;
use App\CoreBundle\Model\Metadata\MetadataMatchInput;
use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\CoreBundle\Service\Metadata\SeriesMetadataEditor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\MapUploadedFile;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The match, the metadata and the cover of a shelf. Every action that changes something answers the shelf (ShelfView).
 *
 * A sub-folder has a match and metadata too. Its actions have its name in the body, and answer its section.
 */
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/shelves/{shelf}', name: 'api_libraries_id_shelves_id_', requirements: ['library' => '\d+', 'shelf' => '\d+'], format: 'json')]
class ShelfMetadataController extends AbstractController
{
    use MetadataRequestTrait;

    public function __construct(
        private readonly ShelfView    $view,
        private readonly CoverManager $covers,
    ) {
    }

    /**
     * Matches the shelf with a series of MangaBaka and reads its metadata, or removes the match. The worker then looks for its
     * sub-folders in the new saga.
     */
    #[Route('/match', name: 'match', methods: ['PUT'])]
    public function match(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] MetadataMatchInput         $input,
        ShelfMetadataUpdater                            $updater,
        ShelfMetadataRefresher                          $refresher,
    ): Response {
        $this->changeMatch($updater, $shelf, $input);
        if ($input->mangabakaId !== null && $this->view->hasSubFolders($shelf)) {
            $refresher->startAgain($shelf);
        }

        return $this->json($this->view->detail($user, $shelf));
    }

    #[Route('/part/match', name: 'part_match', methods: ['PUT'])]
    public function matchPart(
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] ShelfFolderInput           $part,
        #[MapRequestPayload] MetadataMatchInput         $input,
        ShelfMetadataUpdater                            $updater,
    ): Response {
        // A 404 for a folder without books, before anything changes
        $this->view->section($shelf, $part->folder);
        $this->changeMatch($updater, $shelf, $input, $part->folder);

        return $this->json($this->view->section($shelf, $part->folder));
    }

    #[Route('/metadata', name: 'metadata', methods: ['PUT'])]
    public function edit(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] SeriesMetadataInput        $input,
        ShelfMetadataRepository                         $metadataRepository,
        EntityManagerInterface                          $entityManager,
    ): Response {
        $metadata = $metadataRepository->findOrNew($shelf);
        $isNameLocked = $metadata->isLocked('title');
        SeriesMetadataEditor::edit($metadata, $input);
        if ($isNameLocked && !$metadata->isLocked('title')) {
            // Without its lock the name follows the title of RanobeDB, also one that an admin wrote
            $metadata->setProviderTitle($shelf->getName());
        }
        $entityManager->flush();

        return $this->json($this->view->detail($user, $shelf));
    }

    #[Route('/part/metadata', name: 'part_metadata', methods: ['PUT'])]
    public function editPart(
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] ShelfFolderInput           $part,
        #[MapRequestPayload] SeriesMetadataInput        $input,
        EntityManagerInterface                          $entityManager,
    ): Response {
        // As above
        $this->view->section($shelf, $part->folder);
        SeriesMetadataEditor::edit($shelf->findOrNewPart($part->folder), $input);
        $entityManager->flush();

        return $this->json($this->view->section($shelf, $part->folder));
    }

    /**
     * {covers: [{id, url, label}]}: the ones MangaBaka has.
     */
    #[Route('/covers', name: 'covers', methods: ['GET'])]
    public function covers(#[MapEntity(message: 'Shelf not found.')] Shelf $shelf): Response
    {
        return $this->json(['covers' => $this->ask(fn (): array => $this->covers->all($shelf))]);
    }

    #[Route('/cover', name: 'cover_choose', methods: ['PUT'])]
    public function chooseCover(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] CoverInput                 $input,
    ): Response {
        $this->ask(fn () => $this->covers->choose($shelf, $input->cover));

        return $this->json($this->view->detail($user, $shelf));
    }

    #[Route('/cover', name: 'cover_upload', methods: ['POST'])]
    public function uploadCover(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapUploadedFile] UploadedFile|array|null      $file,
    ): Response {
        $this->covers->upload($shelf, self::uploaded($file));

        return $this->json($this->view->detail($user, $shelf));
    }

    /**
     * Back to the cover of a book (ShelfSeriesSorter::findCoverBook()).
     */
    #[Route('/cover', name: 'cover_reset', methods: ['DELETE'])]
    public function resetCover(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
    ): Response {
        $this->covers->reset($shelf);

        return $this->json($this->view->detail($user, $shelf));
    }

    private function changeMatch(ShelfMetadataUpdater $updater, Shelf $shelf, MetadataMatchInput $input, ?string $folder = null): void
    {
        if ($input->mangabakaId === null) {
            $updater->unmatch($shelf, $folder);
        } else {
            $this->ask(static fn () => $updater->update($shelf, $input->mangabakaId, manual: true, folder: $folder));
        }
    }
}
