<?php

namespace App\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Model\Profile\GameProfileRef;
use App\GamesBundle\Service\Code\ProfileCodeList;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The redeem codes of a profile, for every provider whose codes the site reads. A profile of another user, or of a game
 * without codes, is a 404. Every action answers with the whole list.
 */
#[IsGranted('ROLE_USER_GAMES', null, 'Access Denied.')]
#[Route('/api/{provider}/gameProfiles/{gameProfile}/codes', name: 'api_profile_codes_', requirements: ['provider' => '[a-z]+', 'gameProfile' => '\d+'], format: 'json')]
class ApiProfileCodesController extends AbstractController
{
    public function __construct(
        private readonly GameProfileRegistry $registry,
        private readonly ProfileCodeList $codes,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $provider, int $gameProfile, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->codes->of($this->findProfile($user, $provider, $gameProfile)));
    }

    /**
     * The player redeemed the code by hand.
     */
    #[Route('/{code}/confirmation', name: 'confirm', methods: ['PUT'])]
    public function confirm(string $provider, int $gameProfile, string $code, #[CurrentUser] User $user): JsonResponse
    {
        $profile = $this->findProfile($user, $provider, $gameProfile);
        if (!$this->codes->confirm($profile, $code)) {
            throw $this->createNotFoundException('This code is not active any more.');
        }

        return $this->json($this->codes->of($profile));
    }

    #[Route('/{code}/confirmation', name: 'undo_confirmation', methods: ['DELETE'])]
    public function undoConfirmation(string $provider, int $gameProfile, string $code, #[CurrentUser] User $user): JsonResponse
    {
        $profile = $this->findProfile($user, $provider, $gameProfile);
        $this->codes->undoConfirmation($profile, $code);

        return $this->json($this->codes->of($profile));
    }

    private function findProfile(User $user, string $provider, int $id): GameProfileInterface
    {
        $profile = $id > 0 ? $this->registry->resolve($user, new GameProfileRef($provider, $id)) : null;
        if ($profile === null || !$this->codes->supports($profile)) {
            throw $this->createNotFoundException('Game profile not found.');
        }

        return $profile;
    }
}
