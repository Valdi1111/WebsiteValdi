<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\RelinkInput;
use App\MangaBundle\Service\Relink\SeriesRelinker;
use App\MangaBundle\Service\SeriesView;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Relink" of the admins, for a series or a part that is gone from the disk because it was renamed or moved.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiRelinkController extends AbstractController
{
    use LibraryRouteTrait;

    public function __construct(private readonly SeriesRelinker $relinker)
    {
    }

    /**
     * Answers the SeriesDetail.
     */
    #[Route('/parts/{part}/relink', name: 'parts_id_relink', requirements: ['part' => '\d+'], methods: ['POST'])]
    public function relinkPart(
        #[CurrentUser] User                           $user,
        #[MapEntity(message: 'Part not found.')] Part $part,
        #[MapRequestPayload] RelinkInput              $input,
        SeriesView                                    $view,
    ): Response {
        $series = $part->getSeries();
        $this->relinker->relinkPart($part, $input->target);

        return $this->json($view->detail($user, $series));
    }

    /**
     * {candidates}: the series of every library it can be now, the likely ones first.
     */
    #[Route('/series/{series}/relink', name: 'series_id_relink_candidates', requirements: ['series' => '\d+'], methods: ['GET'])]
    public function candidates(#[MapEntity(message: 'Series not found.')] Series $series): Response
    {
        return $this->json(['candidates' => $this->relinker->candidates($series)]);
    }

    /**
     * {library_id, id}: where the series is now.
     */
    #[Route('/series/{series}/relink', name: 'series_id_relink', requirements: ['series' => '\d+'], methods: ['POST'])]
    public function relinkSeries(#[MapEntity(message: 'Series not found.')] Series $series, #[MapRequestPayload] RelinkInput $input): Response
    {
        $relinked = $this->relinker->relinkSeries($series, $input->target);

        return $this->json(['library_id' => $relinked->getLibraryId(), 'id' => $relinked->getId()]);
    }
}
