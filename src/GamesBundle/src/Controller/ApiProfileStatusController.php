<?php

namespace App\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Profile\GameProfileRef;
use App\GamesBundle\Presenter\ProfileStatusViewFactory;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Status\GameProfileStatusCollector;
use App\GamesBundle\Service\Status\LiveReadDeadline;
use App\GamesBundle\Service\Status\ProfileStatusRefreshLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Live status of one game profile, for the dashboard and the status drawer of the games site.
 *
 * The path sits under the API prefix of each provider bundle (/api/hoyoverse...), so the provider client of the page
 * calls it as its own endpoints, but one controller serves every provider: the profile is looked up through
 * GameProfileRegistry, with the role and owner checks of the bot commands. A profile of another user, or of a provider
 * the user has no role for, is not found.
 */
#[IsGranted('ROLE_USER_GAMES', null, 'Access Denied.')]
class ApiProfileStatusController extends AbstractController
{
    /** For all the calls of one status together: the sections not read by then are unavailable */
    private const float MAX_READ_SECONDS = 10.0;

    #[Route(
        '/api/{provider}/gameProfiles/{gameProfile}/status',
        name: 'api_profile_status',
        requirements: ['provider' => '[a-z]+', 'gameProfile' => '\d+'],
        methods: ['GET'],
        format: 'json',
    )]
    public function status(
        Request $request,
        string $provider,
        int $gameProfile,
        #[CurrentUser] User $user,
        GameProfileRegistry $registry,
        GameProfileStatusCollector $collector,
        ProfileStatusViewFactory $viewFactory,
        ProfileStatusRefreshLimiter $refreshLimiter,
        LiveReadDeadline $deadline,
        // ?fresh=1 skips the caches (notes, check-in, endgames) and reads the game APIs again
        #[MapQueryParameter] bool $fresh = false,
    ): JsonResponse {
        $ref = new GameProfileRef($provider, $gameProfile);
        $profile = $registry->resolve($user, $ref) ?? throw $this->createNotFoundException('Game profile not found.');

        // Counted only for a profile of the user, so another user's reference never shows a 429
        if ($fresh) {
            $refreshLimiter->consume($user, $ref);
        }

        // The session is locked while a request uses it (PdoSessionHandler): the dashboard asks for several profiles at
        // once, and a slow game API would hold the others
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        [$status] = $deadline->run(self::MAX_READ_SECONDS, static fn (): array => $collector->collect([$profile], null, $fresh));

        return $this->json($viewFactory->create($status));
    }
}
