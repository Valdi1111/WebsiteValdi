<?php

namespace App\MangaBundle\Controller;

use App\CoreBundle\Attribute\ResolveEntityFromRoute;
use App\CoreBundle\Entity\User;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Model\Api\SeriesInput;
use App\MangaBundle\Model\Api\SeriesListQuery;
use App\MangaBundle\Repository\SeriesRepository;
use App\MangaBundle\Service\SeriesView;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The series of a library and their parts, with the progress of the user. The shape of the answers is in the README of
 * the bundle.
 */
#[ResolveEntityFromRoute(setter: 'setLibrary')]
#[IsGranted('ROLE_USER_MANGA', null, 'Access Denied.')]
#[Route('/api/libraries/{library}', name: 'api_libraries_id_', requirements: ['library' => '\d+'], format: 'json')]
class ApiSeriesController extends AbstractController
{
    use LibraryRouteTrait;

    public function __construct(private readonly SeriesView $view)
    {
    }

    /**
     * One page of the list, searched and sorted on the server: {series, series_count, total_count}.
     */
    #[Route('/series', name: 'series', methods: ['GET'])]
    public function list(
        #[CurrentUser] User $user,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST, mapWhenEmpty: true)] SeriesListQuery $query,
        SeriesRepository    $seriesRepository,
    ): Response {
        $result = $seriesRepository->search($this->library, $user, $query);

        return $this->json(['series' => $this->view->list($user, $result['series'])] + $result);
    }

    #[Route('/series/{series}', name: 'series_id', requirements: ['series' => '\d+'], methods: ['GET'])]
    public function get(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
    ): Response {
        return $this->json($this->view->detail($user, $series));
    }

    #[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
    #[Route('/series/{series}', name: 'series_id_edit', requirements: ['series' => '\d+'], methods: ['PUT'])]
    public function edit(
        #[CurrentUser] User                               $user,
        #[MapEntity(message: 'Series not found.')] Series $series,
        #[MapRequestPayload] SeriesInput                  $input,
        EntityManagerInterface                            $entityManager,
    ): Response {
        $series->setTitle(trim($input->title))->setReadingMode($input->readingMode);
        $entityManager->flush();

        return $this->json($this->view->detail($user, $series));
    }
}
