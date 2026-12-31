<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\CoverInput;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Model\Api\PartMetadataInput;
use App\MangaBundle\Service\CoverManager;
use App\MangaBundle\Service\MetadataEditor;
use App\MangaBundle\Service\MetadataView;
use App\MangaBundle\Service\SeriesView;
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
 * The metadata and the cover of a volume or a chapter. What changes the cover answers the SeriesDetail of its series.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/parts/{part}', name: 'api_libraries_id_parts_id_', requirements: ['library' => '\d+', 'part' => '\d+'], format: 'json')]
class PartMetadataController extends AbstractController
{
    use LibraryRouteTrait;
    use MetadataRequestTrait;

    public function __construct(
        private readonly MetadataView $metadataView,
        private readonly SeriesView   $view,
        private readonly CoverManager $covers,
    ) {
    }

    /**
     * {description, release_date, isbn, locked}
     */
    #[Route('/metadata', name: 'metadata', methods: ['GET'])]
    public function get(#[MapEntity(message: 'Part not found.')] Part $part): Response
    {
        return $this->json($this->metadataView->part($part));
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/metadata', name: 'metadata_edit', methods: ['PUT'])]
    public function edit(
        #[MapEntity(message: 'Part not found.')] Part $part,
        #[MapRequestPayload] PartMetadataInput        $input,
        MetadataEditor                                $editor,
    ): Response {
        $editor->editPart($part, $input);

        return $this->json($this->metadataView->part($part));
    }

    /**
     * {covers: [{id, url, label}]}: the ones MangaBaka has, the ones of the same volume first.
     */
    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/covers', name: 'covers', methods: ['GET'])]
    public function covers(#[MapEntity(message: 'Part not found.')] Part $part): Response
    {
        return $this->json(['covers' => $this->ask(fn (): array => $this->covers->all($part))]);
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/cover', name: 'cover_choose', methods: ['PUT'])]
    public function chooseCover(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
        #[MapRequestPayload] CoverInput               $input,
    ): Response {
        $this->ask(fn () => $this->covers->choose($part, $input->cover));

        return $this->json($this->view->detail($user, $part->getSeries()));
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/cover', name: 'cover_upload', methods: ['POST'])]
    public function uploadCover(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
        #[MapUploadedFile] UploadedFile|array|null    $file,
    ): Response {
        $this->covers->upload($part, self::uploaded($file));

        return $this->json($this->view->detail($user, $part->getSeries()));
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/cover', name: 'cover_reset', methods: ['DELETE'])]
    public function resetCover(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
    ): Response {
        $this->covers->reset($part);

        return $this->json($this->view->detail($user, $part->getSeries()));
    }
}
