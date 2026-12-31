<?php

namespace App\HoyoverseBundle\Controller;

use App\GamesBundle\Model\Code\RedeemCodeRequest;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Service\Code\HoyoverseCodeRedeemer;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A code typed by the user, redeemed on one game profile.
 */
#[IsGranted('ROLE_USER_HOYOVERSE', null, 'Access Denied.')]
#[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
#[Route('/accounts/{account}/gameProfiles/{gameProfile}/codes', name: 'api_hoyoverse_game_profiles_codes_', requirements: ['account' => '\d+', 'gameProfile' => '\d+'], format: 'json')]
class ApiGameProfileCodesController extends AbstractController
{
    public function __construct(private readonly HoyoverseCodeRedeemer $redeemer)
    {
    }

    /**
     * `message` says why a code was refused, in the words of HoYoverse when it answered.
     */
    #[Route('/redeem', name: 'redeem', methods: ['POST'])]
    public function redeem(
        Request $request,
        #[MapEntity(message: 'Account not found.')] HoyoverseAccount $account,
        #[MapEntity(message: 'Game profile not found.')] HoyoverseGameProfile $gameProfile,
        #[MapRequestPayload] RedeemCodeRequest $payload,
    ): Response {
        if ($gameProfile->getAccount()?->getId() !== $account->getId()) {
            throw new NotFoundHttpException('Game profile not found.');
        }
        if (!$this->redeemer->supports($gameProfile)) {
            throw new BadRequestHttpException('The codes of this game cannot be redeemed from here.');
        }

        // The redemptions of a game are some seconds apart (CodeRedeemThrottle), and the other requests of the user would
        // wait for the session
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }

        $result = $this->redeemer->redeem($gameProfile, $payload->getCode());

        return $this->json([
            'status' => $result->redeemed ? 'redeemed' : 'refused',
            'code' => $payload->getCode(),
            'message' => $result->redeemed ? null : $result->message,
        ]);
    }
}
