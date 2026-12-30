<?php

namespace App\BooksBundle\Controller;

use App\BooksBundle\Entity\Shelf;
use App\BooksBundle\Repository\ShelfMetadataRepository;
use App\BooksBundle\Service\Metadata\ShelfMatcher;
use App\BooksBundle\Service\Metadata\ShelfMetadataUpdater;
use App\BooksBundle\Service\ShelfView;
use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\MetadataMatchInput;
use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\CoreBundle\Service\Metadata\SeriesMetadataEditor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The match and the metadata of a shelf. Every action that changes something answers the shelf (ShelfView).
 */
#[IsGranted('ROLE_ADMIN_BOOKS', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/shelves/{shelf}', name: 'api_libraries_id_shelves_id_', requirements: ['library' => '\d+', 'shelf' => '\d+'], format: 'json')]
class ShelfMetadataController extends AbstractController
{
    use MetadataRequestTrait;

    public function __construct(private readonly ShelfView $view)
    {
    }

    /**
     * Matches the shelf with a series of MangaBaka and reads its metadata, or removes the match.
     */
    #[Route('/match', name: 'match', methods: ['PUT'])]
    public function match(
        #[CurrentUser] User                             $user,
        #[MapEntity(message: 'Shelf not found.')] Shelf $shelf,
        #[MapRequestPayload] MetadataMatchInput         $input,
        ShelfMatcher                                    $matcher,
        ShelfMetadataUpdater                            $updater,
    ): Response {
        if ($input->mangabakaId === null) {
            $updater->unmatch($shelf);
        } else {
            $this->ask(static fn () => $updater->update($shelf, $input->mangabakaId, $matcher->readSeries($shelf), manual: true));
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
}
