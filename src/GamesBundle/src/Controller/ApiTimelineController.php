<?php

namespace App\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Service\Timeline\UserTimeline;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER_GAMES', null, 'Access Denied.')]
class ApiTimelineController extends AbstractController
{
    /**
     * Events and banners of the games of the user, from the database only.
     */
    #[Route('/api/timeline', name: 'api_timeline', methods: ['GET'], format: 'json')]
    public function timeline(#[CurrentUser] User $user, UserTimeline $timeline): JsonResponse
    {
        return $this->json($timeline->of($user));
    }
}
