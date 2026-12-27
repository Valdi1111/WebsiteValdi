<?php

namespace App\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Profile\GameProfileRef;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Pull\PullCsvExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * CSV export of the pulls of a game profile: one controller for every provider, under the API prefix of each, like
 * ApiProfileStatusController.
 */
#[IsGranted('ROLE_USER_GAMES', null, 'Access Denied.')]
class ApiPullsExportController extends AbstractController
{
    /**
     * @param ?string $banner key of the banner to export, every banner without it
     */
    #[Route(
        '/api/{provider}/gameProfiles/{gameProfile}/pulls/export',
        name: 'api_pulls_export',
        requirements: ['provider' => '[a-z]+', 'gameProfile' => '\d+'],
        methods: ['GET'],
        format: 'json',
    )]
    public function export(
        string $provider,
        int $gameProfile,
        #[CurrentUser] User $user,
        GameProfileRegistry $registry,
        PullCsvExporter $exporter,
        #[MapQueryParameter] ?string $banner = null,
    ): StreamedResponse {
        $profile = $registry->resolve($user, new GameProfileRef($provider, $gameProfile))
            ?? throw $this->createNotFoundException('Game profile not found.');

        try {
            return $exporter->createResponse($profile, $banner);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
    }
}
