<?php

namespace App\GryphlineBundle\Service\Code;

use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\CodeRedeemerInterface;
use App\GamesBundle\Model\Code\CodeRedeemResult;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Exception\SkportAuthException;
use App\GryphlineBundle\Model\Code\GiftCodeOutcome;
use App\GryphlineBundle\Model\Game\GameInterface;
use App\GryphlineBundle\Model\Game\HasCodeRedemptionInterface;
use App\GryphlineBundle\Service\SkportAuthService;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Codes typed by the user in the chat. Only a redeemed one is saved: a refused one could stop the automatic task from
 * trying it.
 */
class GryphlineCodeRedeemer implements CodeRedeemerInterface
{
    /**
     * @param ServiceCollectionInterface<GameInterface> $locatorByGameBiz
     */
    public function __construct(
        #[AutowireLocator(services: 'gryphline.game.biz', indexAttribute: 'key')]
        private readonly ServiceCollectionInterface $locatorByGameBiz,
        private readonly SkportAuthService $authService,
        private readonly RedeemedCodes $redeemedCodes,
    ) {
    }

    public function supports(GameProfileInterface $profile): bool
    {
        return $profile instanceof GryphlineGameProfile && $this->findGameService($profile) !== null;
    }

    public function redeem(GameProfileInterface $profile, string $code): CodeRedeemResult
    {
        $gameService = $profile instanceof GryphlineGameProfile ? $this->findGameService($profile) : null;
        if ($gameService === null) {
            throw new \InvalidArgumentException('The codes of this game profile cannot be redeemed.');
        }

        try {
            $answer = $gameService->redeemCode($profile, $this->authService->getEndfieldU8Token($profile->getAccount(), $profile->getGameUid()), $code);
        } catch (SkportAuthException) {
            // The flag tells a refused login from an error of the other calls
            return CodeRedeemResult::refused($profile->getAccount()->isTokenRefreshFailed()
                ? 'Gryphline refused the login of this account: log in again on the site.'
                : 'Gryphline could not be reached. Please try again later.');
        }

        if ($answer->outcome !== GiftCodeOutcome::Redeemed) {
            return CodeRedeemResult::refused($answer->message);
        }
        $this->redeemedCodes->record($profile, new RedeemCode($code), CodeOutcome::Redeemed, $answer->code);

        return CodeRedeemResult::redeemed($answer->message);
    }

    private function findGameService(GryphlineGameProfile $profile): ?HasCodeRedemptionInterface
    {
        $gameBiz = (string) $profile->getGameBiz();
        $gameService = $this->locatorByGameBiz->has($gameBiz) ? $this->locatorByGameBiz->get($gameBiz) : null;

        return $gameService instanceof HasCodeRedemptionInterface ? $gameService : null;
    }
}
