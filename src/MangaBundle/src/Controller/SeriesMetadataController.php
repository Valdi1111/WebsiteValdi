<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Controller\MetadataRequestTrait;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Metadata\CoverInput;
use App\CoreBundle\Model\Metadata\MetadataMatchInput;
use App\CoreBundle\Model\Metadata\SeriesMetadataInput;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Service\CoverManager;
use App\MangaBundle\Service\MetadataEditor;
use App\MangaBundle\Service\MetadataUpdater;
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
 * The match, the metadata and the cover of a series. Every action that changes something answers SeriesDetail.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}/series/{series}', name: 'api_libraries_id_series_id_', requirements: ['library' => '\d+', 'series' => '\d+'], format: 'json')]
class SeriesMetadataController extends AbstractController
{
    use LibraryRouteTrait;
    use MetadataRequestTrait;

    public function __construct(
        private readonly SeriesView   $view,
        private readonly CoverManager $covers,
    ) {
    }

    /**
     * Matches the series with one of MangaBaka and reads its metadata, or removes the match.
     */
    #[Route('/match', name: 'match', methods: ['PUT'])]
    public function match(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
        #[MapRequestPayload] MetadataMatchInput           $input,
        MetadataUpdater                                   $updater,
    ): Response {
        if ($input->mangabakaId === null) {
            $updater->unmatch($series);
        } else {
            $this->ask(static fn (): bool => $updater->update($series, $input->mangabakaId, manual: true));
        }

        return $this->json($this->view->detail($user, $series));
    }

    #[Route('/metadata', name: 'metadata', methods: ['PUT'])]
    public function edit(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
        #[MapRequestPayload] SeriesMetadataInput          $input,
        MetadataEditor                                    $editor,
    ): Response {
        $editor->editSeries($series, $input);

        return $this->json($this->view->detail($user, $series));
    }

    /**
     * {covers: [{id, url, label}]}: the ones MangaBaka has.
     */
    #[Route('/covers', name: 'covers', methods: ['GET'])]
    public function covers(#[MapEntity(message: 'Series not found.')] Series $series): Response
    {
        return $this->json(['covers' => $this->ask(fn (): array => $this->covers->all($series))]);
    }

    #[Route('/cover', name: 'cover_choose', methods: ['PUT'])]
    public function chooseCover(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
        #[MapRequestPayload] CoverInput                   $input,
    ): Response {
        $this->ask(fn () => $this->covers->choose($series, $input->cover));

        return $this->json($this->view->detail($user, $series));
    }

    #[Route('/cover', name: 'cover_upload', methods: ['POST'])]
    public function uploadCover(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
        #[MapUploadedFile] UploadedFile|array|null        $file,
    ): Response {
        $this->covers->upload($series, self::uploaded($file));

        return $this->json($this->view->detail($user, $series));
    }

    #[Route('/cover', name: 'cover_reset', methods: ['DELETE'])]
    public function resetCover(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
    ): Response {
        $this->covers->reset($series);

        return $this->json($this->view->detail($user, $series));
    }
}
