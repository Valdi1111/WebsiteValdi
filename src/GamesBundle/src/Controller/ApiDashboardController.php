<?php

namespace App\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * The game profiles of the dashboard, from the database only: the page then asks for the live status of each one
 * (ApiProfileStatusController).
 */
#[IsGranted('ROLE_USER_GAMES', null, 'Access Denied.')]
class ApiDashboardController extends AbstractController
{
    /**
     * Active profiles of the user in the providers they have the role of, in tab order. The account and the profile are
     * those of the provider APIs (/api/{provider}/accounts), except that the account does not repeat its profiles.
     */
    #[Route('/api/gameProfiles', name: 'api_dashboard_profiles', methods: ['GET'], format: 'json')]
    public function profiles(#[CurrentUser] User $user, GameProfileRegistry $registry): JsonResponse
    {
        return $this->json(
            array_map(static fn (GameProfileInterface $profile): array => [
                'provider' => $registry->refOf($profile)->provider,
                'account' => $profile->getAccount(),
                'profile' => $profile,
            ], $registry->findProfilesOf($user)),
            context: [AbstractNormalizer::IGNORED_ATTRIBUTES => ['gameProfiles']],
        );
    }
}
