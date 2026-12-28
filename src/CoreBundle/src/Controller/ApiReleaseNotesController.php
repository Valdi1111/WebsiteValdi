<?php

namespace App\CoreBundle\Controller;

use App\CoreBundle\Service\ReleaseNotes\ReleaseNotesProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The release notes, for the drawer "What's new" of every subdomain (no host on core routes).
 */
#[IsGranted('ROLE_USER', null, 'Access Denied.')]
class ApiReleaseNotesController extends AbstractController
{
    #[Route('/api/release-notes', name: 'api_release_notes', methods: ['GET'], format: 'json')]
    public function apiReleaseNotes(ReleaseNotesProvider $releaseNotes): JsonResponse
    {
        return $this->json($releaseNotes->getReleases());
    }
}
