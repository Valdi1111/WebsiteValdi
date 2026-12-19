<?php

namespace App\ElementagamesBundle\Controller;

use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Model\Gift\GiftRedemption;
use App\ElementagamesBundle\Model\Gift\RedeemCodeRequest;
use App\ElementagamesBundle\Service\ElementagamesRedeemService;
use App\GamesBundle\Security\GameAccountOwnerVoter;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Manual code redemption and redemption history of a game profile.
 */
#[IsGranted('ROLE_USER_ELEMENTAGAMES', null, 'Access Denied.')]
#[IsGranted(GameAccountOwnerVoter::OWNER, subject: 'account')]
#[Route('/accounts/{account}/gameProfiles/{gameProfile}/codes', name: 'api_elementagames_game_profiles_codes_', requirements: ['account' => '\d+', 'gameProfile' => '\d+'], format: 'json')]
class ApiGameProfileCodesController extends AbstractController
{
    public function __construct(
        private readonly ElementagamesRedeemService $redeemService,
    ) {
    }

    #[Route('/redeem', name: 'redeem', methods: ['POST'])]
    public function redeem(
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        #[MapRequestPayload] RedeemCodeRequest $payload,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);

        $result = $this->redeemService->redeem($gameProfile, $payload->getCode());

        return $this->json([
            'status' => $result->status,
            'code' => $result->code,
            'message' => $result->message,
        ]);
    }

    /**
     * Codes redeemed by the role from any source. `redeemed_at` is an ISO 8601 time with the gift site's UTC+8 offset
     * (see GiftRedemption::TIMEZONE), or null when Elementa's time cannot be read.
     */
    #[Route('/history', name: 'history', methods: ['GET'])]
    public function history(
        #[MapEntity(message: 'Account not found.')] ElementagamesAccount $account,
        #[MapEntity(message: 'Game profile not found.')] ElementagamesGameProfile $gameProfile,
        #[MapQueryParameter(options: ['min_range' => 1, 'max_range' => 1000])] int $page = 1,
    ): Response {
        $this->assertProfileOfAccount($account, $gameProfile);

        $history = $this->redeemService->history($gameProfile, $page);

        return $this->json([
            'items' => array_map(static fn (GiftRedemption $item): array => [
                'id' => $item->id,
                'code' => $item->code,
                'redeemed_at' => $item->redeemedAt?->format(\DateTimeInterface::ATOM),
            ], $history->items),
            'total' => $history->total,
            'page' => $history->page,
            'limit' => $history->limit,
        ]);
    }

    private function assertProfileOfAccount(ElementagamesAccount $account, ElementagamesGameProfile $gameProfile): void
    {
        if ($gameProfile->getAccount()?->getId() !== $account->getId()) {
            throw new NotFoundHttpException('Game profile not found.');
        }
    }
}
