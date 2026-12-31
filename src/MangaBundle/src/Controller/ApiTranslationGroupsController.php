<?php

namespace App\MangaBundle\Controller;

use App\MangaBundle\Repository\SeriesRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The translation groups of the series of every library, for the admin who writes the one of a series.
 */
#[IsGranted('ROLE_ADMIN_MANGA', null, 'Access Denied.')]
#[Route('/api/translation-groups', name: 'api_translation_groups', methods: ['GET'], format: 'json')]
class ApiTranslationGroupsController extends AbstractController
{
    public function __invoke(SeriesRepository $seriesRepository): Response
    {
        return $this->json(['translation_groups' => $seriesRepository->findTranslationGroups()]);
    }
}
