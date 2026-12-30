<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Metadata\CoverManager;
use App\BooksBundle\Service\Metadata\ShelfMatcher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\MetadataException;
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
     * Matches the shelf with a series of MangaBaka and reads its metadata, or removes the match. RanobeDB only gives the
     * title and the volumes: when it does not answer, the next refresh takes them.
     */
    #[Route('/match', name: 'match', methods: ['PUT'])]
    public function match(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] MetadataMatchInput         $input,
        ShelfMatcher                                    $matcher,
        ShelfMetadataUpdater                            $updater,
    ): Response {
        $series = null;
        // Without a match no series is looked for: the name may be the title of the wrong one
        if ($input->mangabakaId !== null || $shelf->getRanobedbId() !== null) {
            try {
                $series = $matcher->readSeries($shelf) ?: null;
            } catch (MetadataException) {
            }
        }
        if ($input->mangabakaId === null) {
            $updater->unmatch($shelf, $series);
        } else {
            $this->ask(static fn () => $updater->update($shelf, $input->mangabakaId, $series, manual: true));
        }

        return $this->json($this->view->detail($user, $shelf));
    }

    #[Route('/metadata', name: 'metadata', methods: ['PUT'])]
    public function edit(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] SeriesMetadataInput        $input,
        ShelfMetadataRepository                         $metadataRepository,
        EntityManagerInterface                          $entityManager,
    ): Response {
        SeriesMetadataEditor::edit($metadataRepository->findOrNew($shelf), $input);
        $entityManager->flush();

        return $this->json($this->view->detail($user, $shelf));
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
     * Back to the cover of the first book.
     */
    #[Route('/cover', name: 'cover_reset', methods: ['DELETE'])]
    public function resetCover(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
    ): Response {
        $this->covers->reset($shelf);

        return $this->json($this->view->detail($user, $shelf));
    }
}
